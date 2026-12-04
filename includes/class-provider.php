<?php
defined( 'ABSPATH' ) || exit;

/**
 * Contrato `wfa_payment_providers` (v1): diz ao painel WooFlow, se ele estiver
 * instalado, como configurar o cartão, o PIX e o boleto sem sair do painel.
 *
 * O plugin continua independente: sem o WooFlow ninguém escuta o filtro e a
 * configuração segue só pela tela do WooCommerce. O painel chama estes
 * callbacks depois de conferir a permissão do usuário; aqui não há checagem de
 * capacidade de propósito (nenhuma rota própria é aberta).
 *
 * Gravação: monta o formulário completo (o que não veio volta como está salvo,
 * porque o `process_admin_options()` do WooCommerce grava vazio o campo ausente)
 * e entrega ao gateway por `set_post_data()`. Passa pela validação e pelo filtro
 * de campos sanitizados do gateway (token do webhook, ambiente) e grava a
 * option uma vez. Nunca dispara o gancho clássico de salvar.
 */
class WC_Pagbank_Provider {

	private const CONTRACT = 1;

	public static function register(): void {
		add_filter( 'wfa_payment_providers', array( self::class, 'filter' ), 10, 2 );
	}

	/**
	 * @param mixed $providers
	 * @param mixed $context   `[ 'contract' => [ versões que o painel entende ] ]`.
	 * @return mixed
	 */
	public static function filter( $providers, $context = array() ) {
		$accepted = is_array( $context ) && isset( $context['contract'] ) ? (array) $context['contract'] : array( self::CONTRACT );
		if ( ! is_array( $providers ) || ! in_array( self::CONTRACT, array_map( 'intval', $accepted ), true ) ) {
			return $providers;
		}

		$connected = WC_Pagbank_Connect::connected( WC_Pagbank_API::environment() );

		$providers[] = array(
			'contract' => self::CONTRACT,
			'id'       => 'pagbank',
			'label'    => 'PagBank',
			'methods'  => self::methods( $connected ),
			'read'     => array( self::class, 'read' ),
			'save'     => array( self::class, 'save' ),
			'health'   => array( self::class, 'health' ),
			'actions'  => array(
				'diagnostics' => array(
					'label' => __( 'Executar diagnóstico', 'wooflow-pagbank' ),
					'run'   => array( self::class, 'run_diagnostics' ),
				),
				'public_key'  => array(
					'label'   => __( 'Gerar chave pública', 'wooflow-pagbank' ),
					'confirm' => true,
					'run'     => array( self::class, 'run_public_key' ),
				),
				'connect'     => array(
					'label' => $connected ? __( 'Reconectar conta PagBank', 'wooflow-pagbank' ) : __( 'Conectar conta PagBank', 'wooflow-pagbank' ),
					'run'   => array( self::class, 'run_connect' ),
				),
				'disconnect'  => array(
					'label'           => __( 'Desconectar', 'wooflow-pagbank' ),
					'confirm'         => true,
					'confirm_message' => __( 'Desconectar a conta PagBank desta loja? O cartão, o PIX e o boleto passam a usar o token colado, e a loja não cobra se ele estiver vazio. A autorização no PagBank continua valendo.', 'wooflow-pagbank' ),
					'run'             => array( self::class, 'run_disconnect' ),
				),
			),
		);
		return $providers;
	}

	/** @return array<int,array<string,mixed>> */
	private static function methods( bool $connected ): array {
		$token_inherit = array( 'token' => __( 'Cartão', 'wooflow-pagbank' ) );

		$connect_fields = array(
			array(
				'key'         => 'connect_status',
				'type'        => 'readonly',
				'label'       => __( 'Situação', 'wooflow-pagbank' ),
				'description' => __( 'Com a conta conectada, cartão, PIX e boleto usam este acesso e o campo Token abaixo é ignorado.', 'wooflow-pagbank' ),
			),
			array(
				'key'         => 'connect',
				'type'        => 'action',
				'action'      => 'connect',
				'label'       => $connected ? __( 'Reconectar', 'wooflow-pagbank' ) : __( 'Conectar', 'wooflow-pagbank' ),
				'description' => $connected ? __( 'Use só se o acesso venceu ou para trocar a conta PagBank.', 'wooflow-pagbank' ) : '',
			),
		);
		if ( $connected ) {
			$connect_fields[] = array(
				'key'    => 'disconnect',
				'type'   => 'action',
				'action' => 'disconnect',
				'label'  => __( 'Desconectar', 'wooflow-pagbank' ),
			);
		}

		return array(
			array(
				'gateway_id' => 'dw_pagbank',
				'label'      => __( 'PagBank — Cartão de crédito', 'wooflow-pagbank' ),
				'groups'     => array(
					array(
						'title'  => __( 'Ambiente', 'wooflow-pagbank' ),
						'fields' => array(
							self::field( 'dw_pagbank', 'environment' ),
						),
					),
					array(
						'title'       => __( 'Conta PagBank', 'wooflow-pagbank' ),
						'description' => __( 'Você entra na sua conta PagBank e autoriza o WooFlow a criar, consultar e estornar pagamentos. Conecta o ambiente salvo; para trocar o ambiente, salve antes de conectar.', 'wooflow-pagbank' ),
						'fields'      => $connect_fields,
					),
					array(
						'title'  => __( 'Credenciais', 'wooflow-pagbank' ),
						'fields' => array(
							self::field( 'dw_pagbank', 'token' ),
							self::field( 'dw_pagbank', 'public_key' ),
							array(
								'key'         => 'public_key_action',
								'type'        => 'action',
								'action'      => 'public_key',
								'label'       => __( 'Chave pública', 'wooflow-pagbank' ),
								'description' => __( 'Pede uma chave nova ao PagBank e já a grava. Precisa de token e ambiente salvos.', 'wooflow-pagbank' ),
							),
						),
					),
					array(
						'title'  => __( 'O que o cliente vê', 'wooflow-pagbank' ),
						'fields' => array(
							self::field( 'dw_pagbank', 'title' ),
							self::field( 'dw_pagbank', 'description' ),
							self::field( 'dw_pagbank', 'soft_descriptor' ),
						),
					),
					array(
						'title'  => __( 'Parcelamento', 'wooflow-pagbank' ),
						'fields' => array(
							self::field( 'dw_pagbank', 'max_installments' ),
							self::field( 'dw_pagbank', 'interest_free_installments' ),
							self::field( 'dw_pagbank', 'min_installment_amount' ),
						),
					),
					array(
						'title'  => __( 'Notificações e diagnóstico', 'wooflow-pagbank' ),
						'fields' => array(
							self::field( 'dw_pagbank', 'webhook_token' ),
							array(
								'key'         => 'webhook_url',
								'type'        => 'readonly',
								'label'       => __( 'URL de notificação', 'wooflow-pagbank' ),
								'description' => __( 'Cadastre no pedido pelo campo notification_urls. O plugin envia a URL sozinho quando o site usa HTTPS.', 'wooflow-pagbank' ),
							),
							self::field( 'dw_pagbank', 'debug' ),
							array(
								'key'         => 'diagnostics',
								'type'        => 'action',
								'action'      => 'diagnostics',
								'label'       => __( 'Diagnóstico', 'wooflow-pagbank' ),
								'description' => __( 'Testa o token, a chave pública e a URL do webhook.', 'wooflow-pagbank' ),
							),
						),
					),
				),
			),
			array(
				'gateway_id' => 'dw_pagbank_pix',
				'label'      => __( 'PagBank — PIX', 'wooflow-pagbank' ),
				'inherits'   => $token_inherit,
				'groups'     => array(
					array(
						'title'  => '',
						'fields' => array(
							self::field( 'dw_pagbank_pix', 'title' ),
							self::field( 'dw_pagbank_pix', 'description' ),
							self::field( 'dw_pagbank_pix', 'token' ),
							self::field( 'dw_pagbank_pix', 'pix_expires_in' ),
							self::field( 'dw_pagbank_pix', 'debug' ),
						),
					),
				),
			),
			array(
				'gateway_id' => 'dw_pagbank_boleto',
				'label'      => __( 'PagBank — Boleto', 'wooflow-pagbank' ),
				'inherits'   => $token_inherit,
				'groups'     => array(
					array(
						'title'  => '',
						'fields' => array(
							self::field( 'dw_pagbank_boleto', 'title' ),
							self::field( 'dw_pagbank_boleto', 'description' ),
							self::field( 'dw_pagbank_boleto', 'token' ),
							self::field( 'dw_pagbank_boleto', 'boleto_due_days' ),
							self::field( 'dw_pagbank_boleto', 'debug' ),
						),
					),
				),
			),
		);
	}

	/**
	 * Campo do contrato a partir do `form_fields` do próprio gateway: rótulo,
	 * descrição e opções ficam num lugar só (o gateway), nas duas telas.
	 *
	 * @return array<string,mixed>
	 */
	private static function field( string $gateway_id, string $key ): array {
		$gateway = self::gateway( $gateway_id );
		$def     = $gateway ? ( $gateway->get_form_fields()[ $key ] ?? array() ) : array();
		$types   = array(
			'text'     => 'text',
			'textarea' => 'textarea',
			'password' => 'password',
			'number'   => 'number',
			'select'   => 'select',
			'checkbox' => 'toggle',
		);
		$type    = $types[ $def['type'] ?? 'text' ] ?? 'text';

		$field = array(
			'key'         => $key,
			'type'        => $type,
			'label'       => (string) ( $def['title'] ?? $key ),
			'description' => (string) ( 'toggle' === $type ? ( $def['label'] ?? '' ) : ( $def['description'] ?? '' ) ),
		);
		if ( 'select' === $type ) {
			$field['options'] = array();
			foreach ( (array) ( $def['options'] ?? array() ) as $value => $label ) {
				$field['options'][] = array(
					'value' => (string) $value,
					'label' => (string) $label,
				);
			}
		}
		// Trocar o ambiente com pedido aguardando pagamento: o painel pede confirmação.
		if ( 'environment' === $key ) {
			$field['confirm_change'] = true;
		}
		return $field;
	}

	private static function gateway( string $id ): ?WC_Payment_Gateway {
		if ( ! function_exists( 'WC' ) || ! WC() || ! WC()->payment_gateways() ) {
			return null;
		}
		$all = WC()->payment_gateways()->payment_gateways();
		return isset( $all[ $id ] ) && $all[ $id ] instanceof WC_Payment_Gateway ? $all[ $id ] : null;
	}

	/**
	 * Valores atuais. Segredo sai como `{ set }`; o painel nunca recebe o token.
	 *
	 * @return array<string,mixed>
	 */
	public static function read( string $gateway_id ): array {
		$gateway = self::gateway( $gateway_id );
		if ( ! $gateway ) {
			return array();
		}

		$out = array();
		foreach ( $gateway->get_form_fields() as $key => $def ) {
			$type = $def['type'] ?? 'text';
			if ( in_array( $type, array( 'title', 'webhook_url', 'diagnostics_button', 'pagbank_connect' ), true ) ) {
				continue;
			}
			$value = $gateway->get_option( $key );
			if ( 'password' === $type ) {
				$out[ $key ] = array( 'set' => '' !== trim( (string) $value ) );
			} elseif ( 'checkbox' === $type ) {
				$out[ $key ] = 'yes' === $value;
			} else {
				$out[ $key ] = is_scalar( $value ) ? (string) $value : '';
			}
		}

		if ( 'dw_pagbank' === $gateway_id ) {
			$out['connect_status'] = WC_Pagbank_Connect::status_text();

			$token              = WC_Pagbank_API::webhook_token();
			$out['webhook_url'] = '' !== $token
				? add_query_arg(
					array(
						'wc-api' => 'dw_pagbank_webhook',
						'token'  => $token,
					),
					home_url( '/' )
				)
				: __( 'Salve as configurações para gerar a URL.', 'wooflow-pagbank' );
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $input Só chaves editáveis do formulário.
	 * @return true|array<string,string> true, ou erro por campo.
	 */
	public static function save( string $gateway_id, array $input ) {
		$gateway = self::gateway( $gateway_id );
		if ( ! $gateway ) {
			return array( '_' => __( 'Forma de pagamento não encontrada.', 'wooflow-pagbank' ) );
		}

		$prefix = $gateway->get_field_key( '' );
		$post   = array();
		foreach ( $gateway->get_form_fields() as $key => $def ) {
			$type = $def['type'] ?? 'text';
			if ( 'title' === $type ) {
				continue;
			}
			$saved = $gateway->get_option( $key );
			$sent  = 'enabled' !== $key && array_key_exists( $key, $input );
			$value = $sent ? $input[ $key ] : $saved;

			if ( 'checkbox' === $type ) {
				$on = $sent ? ( true === $value || in_array( $value, array( 1, '1', 'yes', 'true', 'on' ), true ) ) : ( 'yes' === $saved );
				if ( $on ) {
					$post[ $prefix . $key ] = '1';
				}
			} elseif ( 'password' === $type ) {
				// `null` enviado = remover a credencial (o painel só manda com a permissão do Desenvolvedor);
				// em branco = manter a salva.
				$new = $sent && is_scalar( $value ) ? trim( (string) $value ) : '';
				if ( $sent && null === $value ) {
					$post[ $prefix . $key ] = '';
				} else {
					$post[ $prefix . $key ] = wp_slash( '' !== $new ? $new : (string) $saved );
				}
			} elseif ( in_array( $type, array( 'webhook_url', 'diagnostics_button', 'pagbank_connect' ), true ) ) {
				continue; // Campo de exibição: nada a gravar.
			} else {
				$post[ $prefix . $key ] = wp_slash( is_scalar( $value ) ? (string) $value : (string) $saved );
			}
		}

		try {
			$gateway->set_post_data( $post );
			$gateway->process_admin_options();
		} catch ( Throwable $e ) {
			return array( '_' => __( 'O PagBank recusou a alteração. Tente pela tela do WooCommerce.', 'wooflow-pagbank' ) );
		} finally {
			$gateway->set_post_data( array() );
		}

		$errors = method_exists( $gateway, 'get_errors' ) ? (array) $gateway->get_errors() : array();
		if ( $errors ) {
			return array( '_' => wp_strip_all_tags( implode( ' ', $errors ) ) );
		}
		return true;
	}

	/**
	 * Estado do método para o painel (e para a Segurança e Saúde): token vazio ou
	 * ambiente Sandbox. O ambiente é sempre o do Cartão; a conta conectada vale
	 * para os três métodos. Nunca devolve valor de chave.
	 *
	 * @return array{test_mode?:bool,missing_credentials?:bool,message?:string}
	 */
	public static function health( string $gateway_id ): array {
		$main  = get_option( 'woocommerce_dw_pagbank_settings', array() );
		$main  = is_array( $main ) ? $main : array();
		$token = WC_Pagbank_API::token_for( $gateway_id );

		if ( '' === $token ) {
			return array(
				'missing_credentials' => true,
				'message'             => __( 'PagBank: token vazio.', 'wooflow-pagbank' ),
			);
		}
		if ( 'production' !== ( $main['environment'] ?? '' ) ) {
			return array(
				'test_mode' => true,
				'message'   => __( 'PagBank: ambiente Sandbox.', 'wooflow-pagbank' ),
			);
		}
		return array();
	}

	/**
	 * Manda o navegador à autorização do PagBank: `redirect` é o único jeito de uma
	 * ação do painel abrir uma página externa.
	 *
	 * @return array{status:string,checks:array<int,array<string,string>>,redirect?:string}
	 */
	public static function run_connect( array $args = array() ): array {
		$url = WC_Pagbank_Connect::authorize_url();
		if ( null === $url ) {
			return array(
				'checks' => array(
					array(
						'id'     => 'connect',
						'label'  => __( 'Conta PagBank', 'wooflow-pagbank' ),
						'status' => 'error',
						'detail' => __( 'a conexão ainda não está disponível neste ambiente. Use o token.', 'wooflow-pagbank' ),
					),
				),
			);
		}
		return array(
			'status'   => 'ok',
			'checks'   => array(),
			'redirect' => $url,
		);
	}

	/**
	 * @return array{status:string,checks:array<int,array<string,string>>,reload?:bool}
	 */
	public static function run_disconnect( array $args = array() ): array {
		WC_Pagbank_Connect::forget();
		return array(
			'reload' => true,
			'checks' => array(
				array(
					'id'     => 'connect',
					'label'  => __( 'Conta PagBank', 'wooflow-pagbank' ),
					'status' => 'ok',
					'detail' => __( 'desconectada nesta loja. A autorização no PagBank continua valendo.', 'wooflow-pagbank' ),
				),
			),
		);
	}

	/** @return array{status:string,checks:array<int,array<string,string>>} */
	public static function run_diagnostics( array $args = array() ): array {
		return array( 'checks' => WC_Pagbank_Gateway::diagnostics() );
	}

	/** @return array{status:string,checks:array<int,array<string,string>>} */
	public static function run_public_key( array $args = array() ): array {
		$label = __( 'Chave pública do cartão', 'wooflow-pagbank' );
		try {
			WC_Pagbank_Gateway::generate_public_key();
		} catch ( Exception $e ) {
			WC_Pagbank_Logger::log( 'gerar chave pública: ' . $e->getMessage(), 'error' );
			return array(
				'checks' => array(
					array(
						'id'     => 'public_key',
						'label'  => $label,
						'status' => 'error',
						'detail' => __( 'não foi possível gerar. Confira o token e o ambiente no log do WooCommerce.', 'wooflow-pagbank' ),
					),
				),
			);
		}
		return array(
			'checks' => array(
				array(
					'id'     => 'public_key',
					'label'  => $label,
					'status' => 'ok',
					'detail' => __( 'gerada e salva.', 'wooflow-pagbank' ),
				),
			),
		);
	}
}
