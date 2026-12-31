# GÁS FACIL — loja de gás de cozinha

Loja virtual em PHP e MySQL, preparada para rodar localmente no XAMPP. O catálogo oferece botijões Azul, Amarelo, Laranja e Verde; o carrinho calcula os pedidos com preços confirmados pelo servidor. O painel administrativo permite ajustar preços em Kz, acompanhar vendas e clientes, controlar aprovisionamento de estoque e organizar a frota.

## Requisitos

- XAMPP com Apache, PHP 8.1+ e MySQL/MariaDB ativos.
- Extensões PDO e PDO MySQL habilitadas no PHP (padrão no XAMPP).

## Instalação no XAMPP

1. Mantenha o projeto em `C:\xampp\htdocs\GASDECOZINHA`.
2. Inicie **Apache** e **MySQL** no painel do XAMPP.
3. Abra `http://localhost/phpmyadmin`, selecione **Importar** e importe `database/schema.sql`. Isso cria o banco `chama_gas`, as tabelas e os quatro produtos com os preços iniciais.
4. Para bancos que já existiam, importe novamente o mesmo arquivo: ele atualiza o meio de pagamento, cria as tabelas de clientes, cupons, estoque e frota, adiciona o nível mínimo de aprovisionamento, desativa produtos de demonstração e adiciona as novas cores, preservando pedidos anteriores. Os saldos começam em zero; registre as quantidades reais no painel antes de confirmar vendas.
5. Confira a conexão em `config/database.php` caso seu MySQL use outro usuário ou senha. O padrão XAMPP é `127.0.0.1`, banco `chama_gas`, usuário `root` e senha vazia.
6. Abra `http://localhost/GASDECOZINHA/` para a loja.

## Produtos e preços iniciais

- Botijão Azul — **3.000 Kz**.
- Botijão Amarelo — **2.500 Kz**.
- Botijão Laranja — **2.000 Kz**.
- Botijão Verde — **2.000 Kz**.

Os preços podem ser alterados no painel administrativo, sem editar o código nem importar novamente o banco.

## Painel administrativo

Acesse `http://localhost/GASDECOZINHA/admin/login.php`.

- **Acesso inicial:** `1234`
- **Senha inicial:** `@12345`

O painel exibe totais dos pedidos, preços, estoque, clientes/pontos, cupons e frota. O contacto telefónico identifica o cliente; o nome é obrigatório no checkout e o histórico de pedidos concluídos e pontos acompanha esse contacto. Configure o mínimo de aprovisionamento por produto; o painel sinaliza quando o saldo chega a esse nível. Há proteção CSRF, limitação temporária após tentativas de login repetidas e expiração da sessão após 30 minutos de inatividade.

## Pedidos, vendas e estoque

- O cliente pode adicionar vários produtos e quantidades ao carrinho. **Ir para entrega** abre a página dedicada `checkout.php`, onde informa nome, telefone, endereço e pagamento. Só o botão **Finalizar pedido** envia os dados ao servidor e cria o pedido para o Admin.
- Os pagamentos disponíveis são PayPay, transferência bancária, Express e pagamento em mão. O checkout conserva também a opção de crédito para clientes elegíveis. A seleção do método é registada; a aplicação não processa pagamentos eletrónicos.
- Ao surgir um pedido, o cabeçalho do Admin mostra a contagem de pedidos por confirmar e atualiza-a a cada 15 segundos enquanto o painel estiver aberto.
- O envio cria um pedido pendente; isso ainda não conta como venda realizada.
- Cada pedido recebe um código aleatório de rastreio com 32 caracteres. O cliente pode abrir **Acompanhar pedido** na confirmação ou usar o link **Rastrear pedido** na loja para consultar itens, endereço, pagamento, total e histórico de estados.
- A página de rastreio atualiza automaticamente. Quando o Admin muda o estado para **Em entrega**, ela mostra “Seu pedido está a caminho”. Para aviso por SMS/WhatsApp com a página fechada, é necessário configurar um provedor de mensagens externo.
- Ao mudar o estado do pedido para **Confirmado**, **Em entrega** ou **Concluído**, o sistema confere e baixa o estoque numa transação e registra a venda. A mesma confirmação não baixa o saldo duas vezes.
- Se o pedido confirmado for reaberto como **Novo** ou **Cancelado**, o saldo é devolvido. Não é possível confirmar o pedido se o estoque disponível for insuficiente.
- A área **Estoque disponível** recebe ajustes positivos para reposição e negativos para perdas/correções; cada ajuste gera um histórico de movimentação.
- Ao concluir uma entrega, o cliente recebe 20 pontos. Cancelar uma compra concluída reverte esses pontos. O histórico é identificado pelo número de telefone.

## Cupons e compras a crédito

- Crie cupons no painel com código, desconto percentual ou fixo, compra mínima, limite de usos e validade opcional. O cliente aplica o cupom no checkout; o servidor valida novamente o código antes de registrar o pedido.
- O uso do cupom é contado quando o pedido é enviado, inclusive enquanto aguarda confirmação.
- A opção de crédito exige pelo menos **10 compras concluídas e 200 pontos**. Cada compra concluída concede 20 pontos. O crédito acrescenta **5% de juros simples** sobre o valor após o cupom; frete não está incluído.
- A elegibilidade, desconto, juros e total são calculados no servidor. O cliente recebe uma mensagem com seu histórico se ainda não estiver elegível.
- Após confirmar a venda, o painel exibe o saldo a receber e permite registrar pagamentos parciais. O total em aberto é atualizado automaticamente e não aceita recebimento acima da dívida.

## Frota e rotas

Cadastre matrícula, modelo e motorista na seção **Frota e rotas**. Depois crie rotas com data e veículo, atribua pedidos pendentes ou confirmados e acompanhe as paradas/endereço. O estado da rota pode ser Planejada, Em andamento ou Concluída. O andamento de cada venda continua sendo controlado pelo estado do pedido.

Antes de publicar em servidor, defina `ADMIN_USER` e `ADMIN_PASSWORD` nas variáveis de ambiente do PHP para substituir as credenciais iniciais. Nunca mantenha a senha padrão em produção.

## Estrutura principal

- `index.php` e `checkout.php` — vitrine/carrinho e página dedicada de finalização.
- `track-order.php` e `api/track-order.php` — consulta pública protegida pelo código aleatório de rastreio.
- `admin/login.php` e `admin/index.php` — autenticação e painel de gestão.
- `api/create-order.php` — validação e gravação de pedidos.
- `app/Core/` — infraestrutura: PDO, sessão, HTTP e respostas JSON.
- `app/Controllers/` — entrada HTTP e mapeamento de erros para respostas do cliente.
- `app/Services/` — regras de negócio de pedidos, cupões, crédito e validação.
- `app/Repositories/` — acesso SQL isolado em consultas/prepared statements.
- `app/Security/` — autenticação Admin, CSRF, sessão e limite de requisições.
- `app/Views/` — reservado para templates MVC; as páginas PHP atuais continuam como Views compatíveis.
- `config/database.php` — ponto de compatibilidade para módulos existentes e delegado ao núcleo PDO central.
- `database/schema.sql` — estrutura do banco e produtos iniciais.
- `assets/css/` e `assets/js/` — interface responsiva e carrinho.

## Arquitetura e segurança

- A criação de pedidos usa Controller → Service → Repository, mantendo validação e transação fora dos arquivos públicos da API.
- SQL usa PDO com prepared statements e modo de emulação desativado.
- Sessões usam cookie HTTP-only, SameSite Strict e HTTPS quando disponível.
- Ações administrativas usam CSRF e expiração por inatividade; o login tem bloqueio temporário após tentativas repetidas.
- Checkout dedicado usa CSRF próprio e o endpoint de pedido aplica limite de requisições por IP.
- Headers protegem contra MIME sniffing, frame embedding e origens indevidas.
- Pastas `app/`, `config/`, `includes/`, `database/` e `.git/` são bloqueadas pelo Apache diretamente.

O frete é combinado com o cliente e não está incluído no total apresentado. PayPay, transferência bancária, Express, pagamento em mão e crédito são registados como formas de pagamento; não há integração direta com os provedores eletrónicos. Antes de publicar na internet, configure HTTPS, credenciais de banco de privilégio mínimo, proteção contra abuso e os dados comerciais/legais da empresa.
