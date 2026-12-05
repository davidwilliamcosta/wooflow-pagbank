# WooFlow PagBank for WooCommerce

Cartão de crédito, PIX e boleto no WooCommerce pela [API de pedidos do PagBank](https://developer.pagbank.com.br/). O checkout usa o mesmo desenho do WooFlow Stone: bandeiras, campos lado a lado, QR Code, linha digitável e a linha “Pagamento 100% seguro”.

O número do cartão é criptografado no navegador com `PagSeguro.encryptCard()` e a chave pública da conta. O servidor recebe só o campo `encrypted`.

## Requisitos

- WordPress 6.4+
- WooCommerce 8+
- PHP 8.1+ com OpenSSL
- Conta PagBank e, para PIX, uma chave PIX ativa
- Para conectar a conta pelo painel: WooFlow Admin 0.75.0+

## Conectar a conta PagBank

É o caminho recomendado: o lojista não precisa gerar nem colar token.

1. No WooFlow, abra **Pagamentos → PagBank — Cartão de crédito**. Fora do WooFlow, use **WooCommerce → Configurações → Pagamentos**.
2. Deixe o ambiente salvo em **Produção**.
3. Em **Conta PagBank**, clique em **Conectar conta PagBank**, entre na conta e autorize o WooFlow. O link de autorização vale por 15 minutos.
4. Na volta, a situação mostra a conta conectada e a chave pública do cartão já vem gerada.

Com a conta conectada, cartão, PIX e boleto usam esse acesso e os campos Token são ignorados. O acesso é renovado sozinho. **Reconectar** serve para quando a renovação falhou ou para trocar de conta. **Desconectar** apaga o acesso desta loja e volta a usar o token colado, sem revogar a autorização no PagBank.

## Token de produção

Sem conexão, a loja usa um token colado. O token da loja é o de produção, gerado na conta PagBank do lojista. O token do [Portal do Desenvolvedor](https://portaldev.pagbank.com.br/tokens) serve só para teste e não autentica em produção. A referência do PagBank está em [Token de autenticação](https://developer.pagbank.com.br/docs/token-de-autenticacao).

1. Acesse a conta no computador, em [minhaconta.pagbank.com.br](https://minhaconta.pagbank.com.br/).
2. No menu lateral, abra **Vendas → Plataformas e Checkout → Integrações**.
3. Gere o token de produção. Se ele já existir, use **Enviar por e-mail**. O token chega no e-mail cadastrado na conta.
4. No plugin, deixe o ambiente em **Produção** e cole esse token.

Gerar um token novo invalida o anterior. Quem ainda usa o token antigo deixa de autenticar. Depois de colar o token, gere a chave pública do cartão na mesma tela do plugin. O PIX também precisa de uma chave PIX cadastrada na conta.

## Configuração

1. Ative o plugin.
2. Em **WooCommerce → Configurações → Pagamentos**, abra **PagBank — Cartão de crédito**.
3. Escolha sandbox ou produção. O ambiente vale também para PIX e boleto.
4. Conecte a conta PagBank, como na seção acima, ou cole o token de produção.
5. Se usou o token, gere a chave pública no botão da própria tela. Ela precisa ser criada com esse token.
6. Salve. O plugin gera o token do webhook e mostra a URL.
7. Ative os métodos que a loja vai oferecer.

Com o site em HTTPS, cada pedido envia `notification_urls` apontando para `/?wc-api=dw_pagbank_webhook&token=...`. O plugin só aceita a notificação se o token da URL bater.

- **Token colado à mão:** a assinatura também é exigida, em `x-authenticity-token` (SHA-256 de `token-corpo`) ou em `x-payload-signature` (chave pública de webhook).
- **Conta conectada pelo Connect:** o PagBank assina com um token que a loja não recebe, então a assinatura não é conferida. Trate a URL do webhook como segredo.

Nos dois casos o corpo do aviso só indica a cobrança: o status aplicado ao pedido vem sempre de uma consulta à API do PagBank. Se a consulta falhar, o plugin responde 503 para o PagBank enviar de novo.

## O que o comprador vê

- Cartão: CPF/CNPJ, número, nome, validade, CVV e parcelas. O parcelamento divide o total do pedido; juros, se existirem, são os da conta PagBank.
- PIX: QR Code, copia e cola, contagem e atualização automática da página quando o pagamento cai.
- Boleto: PDF e linha digitável. Valor mínimo de R$ 0,20.

Cartão aprovado na hora conclui o pedido. PIX e boleto ficam aguardando até o webhook, a consulta da página ou o botão **Consultar PagBank** no pedido.

## Estorno

O estorno do WooCommerce chama `POST /charges/{id}/cancel` com o valor em centavos. O detalhe de uma falha fica no log `wooflow-pagbank`, em **WooCommerce → Status → Logs**.

Um estorno feito no painel do PagBank, total ou parcial, chega pelo webhook e vira reembolso no pedido. Todo estorno grava uma nota com o valor.
