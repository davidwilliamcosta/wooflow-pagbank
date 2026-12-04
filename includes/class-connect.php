<?php
defined( 'ABSPATH' ) || exit;

/**
 * Conexão da conta do lojista pelo PagBank Connect.
 *
 * A aplicação WooFlow tem um único endereço de retorno e um `client_secret`, que
 * ficam no intermediário (plugin WooFlow PagBank Connect Broker). A loja manda o
 * lojista para o intermediário, recebe o código de volta no próprio admin e pede
 * ao intermediário a troca e a renovação. O PKCE amarra o código à loja que
 * começou o pedido. O intermediário não guarda token de loja.
 *
 * O `refresh_token` muda a cada renovação e o anterior deixa de valer, então só
 * um processo pode renovar por vez (trava em option).
 */
class WC_Pagbank_Connect {

	private const BROKER_URL    = 'https://connect.wooflow.com.br/wp-json/wooflow-connect/v1';
	private const ENVIRONMENTS  = array( 'production' );
	private const REFRESH_EVENT = 'wooflow_pagbank_connect_refresh';
	private const NONCE         = 'wooflow_pagbank_connect';

	public static function init(): void {
		add_action( 'admin_post_wooflow_pagbank_connect', array( self::class, 'start' ) );
		add_action( 'admin_post_wooflow_pagbank_connect_callback', array( self::class, 'callback' ) );
		add_action( 'admin_post_wooflow_pagbank_disconnect', array( self::class, 'disconnect' ) );
		add_action( self::REFRESH_EVENT, array( self::class, 'refresh_due' ) );

		if ( ! wp_next_scheduled( self::REFRESH_EVENT ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::REFRESH_EVENT );
		}
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::REFRESH_EVENT );
	}

	public static function broker_url(): string {
		$url = defined( 'WOOFLOW_PAGBANK_CONNECT_BROKER' ) ? (string) WOOFLOW_PAGBANK_CONNECT_BROKER : self::BROKER_URL;
		return untrailingslashit( (string) apply_filters( 'wooflow_pagbank_connect_broker', $url ) );
	}

	/**
	 * Ambientes em que a aplicação WooFlow já existe no PagBank.
	 */
	public static function available( string $environment ): bool {
		$enabled = defined( 'WOOFLOW_PAGBANK_CONNECT_ENVIRONMENTS' ) ? (array) WOOFLOW_PAGBANK_CONNECT_ENVIRONMENTS : self::ENVIRONMENTS;
		$enabled = (array) apply_filters( 'wooflow_pagbank_connect_environments', $enabled );
		return '' !== self::broker_url() && in_array( $environment, $enabled, true );
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public static function data( string $environment ): ?array {
		$data = get_option( self::option( $environment ), null );
		return is_array( $data ) && '' !== (string) ( $data['access_token'] ?? '' ) ? $data : null;
	}

	public static function connected( string $environment ): bool {
		return null !== self::data( $environment );
	}

	/**
	 * Token da conta conectada. Vazio quando o acesso venceu e a renovação falhou:
	 * a loja conectada não volta sozinha para o token colado de outra conta.
	 */
	public static function access_token( string $environment ): string {
		$data = self::data( $environment );
		if ( null === $data ) {
			return '';
		}
		if ( (int) ( $data['expires_at'] ?? 0 ) > time() ) {
			return (string) $data['access_token'];
		}

		$fresh = self::refresh( $environment );
		return null !== $fresh ? (string) $fresh['access_token'] : '';
	}

	public static function refresh_due(): void {
		foreach ( array( 'production', 'sandbox' ) as $environment ) {
			$data = self::data( $environment );
			if ( null !== $data && self::needs_refresh( $data ) ) {
				self::refresh( $environment );
			}
		}
	}

	public static function start(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Você não tem permissão para conectar a conta PagBank.', 'wooflow-pagbank' ), 403 );
		}
		check_admin_referer( self::NONCE );

		$url = self::authorize_url();
		if ( null === $url ) {
			self::back( 'error', 'unavailable' );
		}

		wp_redirect( $url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- intermediário do WooFlow.
		exit;
	}

	/**
	 * Endereço do intermediário que leva o lojista à autorização do PagBank, para
	 * o ambiente salvo. Guarda o PKCE e o usuário que pediu. null quando a
	 * conexão não existe neste ambiente. Quem chama confere a permissão.
	 */
	public static function authorize_url(): ?string {
		$environment = WC_Pagbank_API::environment();
		if ( ! self::available( $environment ) ) {
			return null;
		}

		$verifier = self::base64url( random_bytes( 48 ) );
		$state    = wp_generate_password( 40, false, false );
		set_transient(
			'dw_pbk_connect_' . $state,
			array(
				'verifier'    => $verifier,
				'environment' => $environment,
				'user_id'     => get_current_user_id(),
			),
			15 * MINUTE_IN_SECONDS
		);

		return add_query_arg(
			array(
				'environment' => $environment,
				'return'      => rawurlencode( self::redirect_uri() ),
				'state'       => $state,
				'challenge'   => self::base64url( hash( 'sha256', $verifier, true ) ),
			),
			self::broker_url() . '/authorize'
		);
	}

	public static function callback(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Você não tem permissão para conectar a conta PagBank.', 'wooflow-pagbank' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- o state de uso único faz o papel do nonce.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$pending = '' !== $state && preg_match( '/^[A-Za-z0-9]{40}$/', $state ) ? get_transient( 'dw_pbk_connect_' . $state ) : false;
		if ( is_array( $pending ) ) {
			delete_transient( 'dw_pbk_connect_' . $state );
		}
		if ( ! is_array( $pending ) || (int) ( $pending['user_id'] ?? 0 ) !== get_current_user_id() ) {
			self::back( 'error', 'state' );
		}
		if ( '' !== $error ) {
			WC_Pagbank_Logger::log( 'connect: autorização recusada (' . $error . ')', 'warning' );
			self::back( 'error', 'access_denied' === $error ? 'denied' : 'authorize' );
		}
		if ( '' === $code ) {
			self::back( 'error', 'authorize' );
		}

		$environment = 'production' === ( $pending['environment'] ?? '' ) ? 'production' : 'sandbox';
		$body        = self::broker_request(
			'/token',
			array(
				'environment'   => $environment,
				'code'          => $code,
				'code_verifier' => (string) $pending['verifier'],
			)
		);
		if ( null === $body ) {
			self::back( 'error', 'token' );
		}

		$data = self::store( $environment, $body );
		if ( null === $data ) {
			self::back( 'error', 'token' );
		}

		try {
			$key = ( new WC_Pagbank_API( (string) $data['access_token'], $environment ) )->create_card_public_key();
		} catch ( Exception $e ) {
			WC_Pagbank_Logger::log( 'connect: chave pública ' . $e->getMessage(), 'error' );
			self::back( 'warning', 'public_key' );
		}

		$data['public_key'] = $key;
		update_option( self::option( $environment ), $data, false );

		$settings               = get_option( 'woocommerce_dw_pagbank_settings', array() );
		$settings               = is_array( $settings ) ? $settings : array();
		$settings['public_key'] = $key;
		update_option( 'woocommerce_dw_pagbank_settings', $settings );

		self::back( 'success', 'connected' );
	}

	public static function disconnect(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Você não tem permissão para desconectar a conta PagBank.', 'wooflow-pagbank' ), 403 );
		}
		check_admin_referer( self::NONCE );

		self::forget();
		self::back( 'success', 'disconnected' );
	}

	/**
	 * Apaga a conexão do ambiente salvo e a chave pública que ela gerou. Não
	 * revoga a autorização no PagBank. Quem chama confere a permissão.
	 */
	public static function forget(): void {
		$environment = WC_Pagbank_API::environment();
		$data        = get_option( self::option( $environment ), null );
		delete_option( self::option( $environment ) );

		$settings = get_option( 'woocommerce_dw_pagbank_settings', array() );
		if ( is_array( $settings ) && is_array( $data ) && '' !== (string) ( $data['public_key'] ?? '' )
			&& trim( (string) ( $settings['public_key'] ?? '' ) ) === (string) $data['public_key'] ) {
			$settings['public_key'] = '';
			update_option( 'woocommerce_dw_pagbank_settings', $settings );
		}
	}

	/**
	 * Texto de uma linha com o estado da conexão do ambiente salvo, para o painel.
	 * Inclui o aviso do último retorno do PagBank, uma vez só.
	 */
	public static function status_text(): string {
		$environment = WC_Pagbank_API::environment();
		$data        = self::data( $environment );
		$label       = 'production' === $environment ? __( 'produção', 'wooflow-pagbank' ) : __( 'sandbox', 'wooflow-pagbank' );

		if ( null !== $data ) {
			$text = sprintf(
				/* translators: 1: environment, 2: PagBank account id */
				__( 'Conectada em %1$s (%2$s).', 'wooflow-pagbank' ),
				$label,
				'' !== (string) ( $data['account_id'] ?? '' ) ? (string) $data['account_id'] : __( 'sem identificação', 'wooflow-pagbank' )
			);
			if ( (int) ( $data['expires_at'] ?? 0 ) <= time() ) {
				$text .= ' ' . __( 'O acesso venceu e não foi renovado: conecte de novo.', 'wooflow-pagbank' );
			}
		} elseif ( self::available( $environment ) ) {
			/* translators: %s: environment */
			$text = sprintf( __( 'Não conectada em %s.', 'wooflow-pagbank' ), $label );
		} else {
			$text = __( 'A conexão pela conta PagBank ainda não está disponível. Use o token.', 'wooflow-pagbank' );
		}

		$notice = self::take_notice();
		return null !== $notice ? $notice['message'] . ' ' . $text : $text;
	}

	/**
	 * Aviso do último retorno do PagBank para o usuário. O retorno volta para a
	 * tela do cartão sem parâmetros, para o redirecionamento do WooFlow levá-lo à
	 * gaveta, então a mensagem fica guardada até alguém lê-la.
	 *
	 * @return array{status:string,message:string}|null
	 */
	private static function take_notice(): ?array {
		$key    = 'dw_pbk_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return null;
		}
		delete_transient( $key );

		$message = self::messages()[ (string) ( $notice['reason'] ?? '' ) ] ?? '';
		return '' !== $message ? array( 'status' => (string) $notice['status'], 'message' => $message ) : null;
	}

	/**
	 * @return array<string,string>
	 */
	private static function messages(): array {
		return array(
			'connected'    => __( 'Conta PagBank conectada. A chave pública do cartão foi gerada.', 'wooflow-pagbank' ),
			'disconnected' => __( 'Conta PagBank desconectada nesta loja.', 'wooflow-pagbank' ),
			'unavailable'  => __( 'A conexão pela conta PagBank ainda não está disponível nesta versão.', 'wooflow-pagbank' ),
			'state'        => __( 'A autorização expirou ou veio de outra sessão. Conecte de novo.', 'wooflow-pagbank' ),
			'denied'       => __( 'A autorização foi recusada na tela do PagBank.', 'wooflow-pagbank' ),
			'authorize'    => __( 'O PagBank não devolveu a autorização. Tente de novo.', 'wooflow-pagbank' ),
			'token'        => __( 'O PagBank não liberou o acesso à conta. O detalhe está no log do WooCommerce.', 'wooflow-pagbank' ),
			'public_key'   => __( 'Conta conectada, mas a chave pública do cartão não foi gerada. Use o botão Gerar chave pública.', 'wooflow-pagbank' ),
		);
	}

	/**
	 * Linha da tela de configuração do cartão.
	 *
	 * @param array<string,mixed> $field
	 */
	public static function render_field( array $field ): string {
		$environment = WC_Pagbank_API::environment();
		$data        = self::data( $environment );
		$label       = 'production' === $environment ? __( 'produção', 'wooflow-pagbank' ) : __( 'sandbox', 'wooflow-pagbank' );

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( (string) ( $field['title'] ?? '' ) ); ?></th>
			<td class="forminp">
				<?php self::render_notice(); ?>
				<?php if ( null !== $data ) : ?>
					<p>
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: environment, 2: PagBank account id */
								__( 'Conta conectada em %1$s: %2$s.', 'wooflow-pagbank' ),
								$label,
								'' !== (string) ( $data['account_id'] ?? '' ) ? (string) $data['account_id'] : __( 'sem identificação', 'wooflow-pagbank' )
							)
						);
						?>
					</p>
					<?php if ( (int) ( $data['expires_at'] ?? 0 ) <= time() ) : ?>
						<p><strong><?php esc_html_e( 'O acesso venceu e não foi renovado. Conecte a conta de novo.', 'wooflow-pagbank' ); ?></strong></p>
					<?php endif; ?>
					<p>
						<a class="button" href="<?php echo esc_url( self::action_url( 'wooflow_pagbank_connect' ) ); ?>"><?php esc_html_e( 'Conectar de novo', 'wooflow-pagbank' ); ?></a>
						<a class="button" href="<?php echo esc_url( self::action_url( 'wooflow_pagbank_disconnect' ) ); ?>"><?php esc_html_e( 'Desconectar', 'wooflow-pagbank' ); ?></a>
					</p>
					<p class="description"><?php esc_html_e( 'Com a conta conectada, cartão, PIX e boleto usam este acesso, e o campo Token abaixo é ignorado.', 'wooflow-pagbank' ); ?></p>
				<?php elseif ( self::available( $environment ) ) : ?>
					<p>
						<a class="button button-primary" href="<?php echo esc_url( self::action_url( 'wooflow_pagbank_connect' ) ); ?>"><?php esc_html_e( 'Conectar conta PagBank', 'wooflow-pagbank' ); ?></a>
					</p>
					<p class="description">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: environment */
								__( 'Você entra na sua conta PagBank e autoriza o WooFlow a criar, consultar e estornar pagamentos. Conecta o ambiente salvo (%s). Para trocar o ambiente, salve antes de conectar.', 'wooflow-pagbank' ),
								$label
							)
						);
						?>
					</p>
				<?php else : ?>
					<p class="description"><?php esc_html_e( 'A conexão pela conta PagBank ainda não está disponível nesta versão. Use o token abaixo.', 'wooflow-pagbank' ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	private static function render_notice(): void {
		$notice = self::take_notice();
		if ( null === $notice || ! in_array( $notice['status'], array( 'success', 'warning', 'error' ), true ) ) {
			return;
		}

		printf(
			'<div class="notice inline notice-%1$s"><p>%2$s</p></div>',
			esc_attr( $notice['status'] ),
			esc_html( $notice['message'] )
		);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	private static function refresh( string $environment ): ?array {
		$lock = 'wooflow_pagbank_connect_lock_' . $environment;
		if ( ! add_option( $lock, time(), '', false ) ) {
			if ( time() - (int) get_option( $lock, 0 ) < MINUTE_IN_SECONDS ) {
				return null;
			}
			update_option( $lock, time(), false );
		}

		try {
			$data = self::data( $environment );
			if ( null === $data || '' === (string) ( $data['refresh_token'] ?? '' ) ) {
				return null;
			}

			$body = self::broker_request(
				'/refresh',
				array(
					'environment'   => $environment,
					'refresh_token' => (string) $data['refresh_token'],
				)
			);
			if ( null === $body ) {
				return null;
			}

			$fresh = self::store( $environment, $body, $data );
			return $fresh;
		} finally {
			delete_option( $lock );
		}
	}

	/**
	 * @param array<string,mixed> $data
	 */
	private static function needs_refresh( array $data ): bool {
		$issued   = (int) ( $data['issued_at'] ?? 0 );
		$expires  = (int) ( $data['expires_at'] ?? 0 );
		$lifetime = max( 0, $expires - $issued );
		$margin   = min( 30 * DAY_IN_SECONDS, intdiv( $lifetime, 2 ) );
		return $expires - time() <= $margin;
	}

	/**
	 * @param array<string,mixed>      $body
	 * @param array<string,mixed>|null $previous
	 * @return array<string,mixed>|null
	 */
	private static function store( string $environment, array $body, ?array $previous = null ): ?array {
		$access  = (string) ( $body['access_token'] ?? '' );
		$refresh = (string) ( $body['refresh_token'] ?? '' );
		if ( '' === $access || '' === $refresh ) {
			WC_Pagbank_Logger::log( 'connect: resposta sem access_token ou refresh_token', 'error' );
			return null;
		}

		$now  = time();
		$data = array(
			'access_token'  => $access,
			'refresh_token' => $refresh,
			'issued_at'     => $now,
			'expires_at'    => $now + max( 0, (int) ( $body['expires_in'] ?? 0 ) ),
			'account_id'    => (string) ( $body['account_id'] ?? $previous['account_id'] ?? '' ),
			'scope'         => (string) ( $body['scope'] ?? $previous['scope'] ?? '' ),
			'public_key'    => (string) ( $previous['public_key'] ?? '' ),
		);
		update_option( self::option( $environment ), $data, false );
		return $data;
	}

	/**
	 * @param array<string,string> $payload
	 * @return array<string,mixed>|null
	 */
	private static function broker_request( string $path, array $payload ): ?array {
		$response = wp_remote_post(
			self::broker_url() . $path,
			array(
				'timeout'   => 30,
				'sslverify' => true,
				'headers'   => array(
					'Content-Type'  => 'application/json',
					'Accept'        => 'application/json',
					'User-Agent'    => 'WooFlow-PagBank/' . WOOFLOW_PAGBANK_VERSION,
				),
				'body'      => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			WC_Pagbank_Logger::log( 'connect ' . $path . ' falhou: ' . $response->get_error_message(), 'error' );
			return null;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body = is_array( $body ) ? $body : array();
		if ( $code < 200 || $code >= 300 ) {
			WC_Pagbank_Logger::log( sprintf( 'connect %s HTTP %d %s', $path, $code, self::error_summary( $body ) ), 'error' );
			return null;
		}
		return $body;
	}

	/**
	 * @param array<string,mixed> $body
	 */
	private static function error_summary( array $body ): string {
		$parts = array();
		foreach ( (array) ( $body['error_messages'] ?? array() ) as $message ) {
			if ( is_array( $message ) ) {
				$parts[] = trim( ( $message['code'] ?? '' ) . ' ' . ( $message['description'] ?? '' ) );
			}
		}
		if ( isset( $body['error'] ) && is_scalar( $body['error'] ) ) {
			$parts[] = (string) $body['error'];
		}
		if ( isset( $body['http_code'] ) ) {
			$parts[] = 'PagBank HTTP ' . (int) $body['http_code'];
		}
		$parts = array_filter( $parts );
		return $parts ? implode( ' | ', $parts ) : 'sem detalhe';
	}

	private static function option( string $environment ): string {
		return 'wooflow_pagbank_connect_' . ( 'production' === $environment ? 'production' : 'sandbox' );
	}

	private static function redirect_uri(): string {
		return admin_url( 'admin-post.php?action=wooflow_pagbank_connect_callback' );
	}

	private static function action_url( string $action ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . $action ), self::NONCE );
	}

	private static function settings_url(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=checkout&section=dw_pagbank' );
	}

	/**
	 * @return never
	 */
	private static function back( string $status, string $reason ): void {
		set_transient(
			'dw_pbk_notice_' . get_current_user_id(),
			array(
				'status' => $status,
				'reason' => $reason,
			),
			10 * MINUTE_IN_SECONDS
		);
		// Sem parâmetros: com o WooFlow ativo, o redirecionamento da aba Pagamentos leva à gaveta.
		wp_safe_redirect( self::settings_url() );
		exit;
	}

	private static function base64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}
}
