# Apelido de cliente para o Pedro (spec)

Pedido do Felipe em 17/12/2026. Um porteiro escreveu "Sérgio, Solar dos Ipês, ruído". O cliente é o
Condomínio Parque das Castanheiras, que tem duas torres, Ipês e Palmeiras. Ninguém no cadastro se chama
"Solar dos Ipês", então o Pedro não achou o cliente. A regra dita: quando o porteiro disser "Ipês", é a torre
Ipês do Parque das Castanheiras.

Decisão do Felipe (17/12/2026): o apelido fica **em dado, por cliente**, e não numa frase fixa no `Contexto.php`.

## Histórias

1. **Achar o cliente pelo apelido.** Quem escreve "Solar dos Ipês", "Ipês" ou "Palmeiras" é reconhecido como
   o cliente dono do apelido, pelo mesmo caminho do nome (`DiretorioGestor::candidatosPorNome`).
2. **Saber a torre.** O apelido pode carregar um complemento ("torre Ipês"). O Pedro o usa na conversa e o
   registra no atendimento aberto no Gestor, para o técnico saber aonde ir.
3. **Cuidar do apelido.** Quem tem acesso de administração do suporte cria, edita e apaga apelidos de um
   cliente, sem mexer em código nem esperar publicação.

## Requisitos

- **FR-1** Apelido pertence a um cliente do Gestor (`gestor_cliente_id`), tem o texto e um complemento opcional.
  Um cliente pode ter vários; o mesmo texto não pode apontar para dois clientes (a busca ficaria ambígua).
- **FR-2** A busca por nome trata o apelido como mais um nome do cliente (junto de fantasia, nome e razão),
  com a mesma tolerância a acento e grafia. Apelido de uma palavra só ("Ipês") só vale se for exato, para não
  trazer cadastro de nome parecido.
- **FR-3** O apelido com complemento entra no pedido do Pedro como fato do cliente ("quem diz Ipês fala da torre
  Ipês"), e o complemento vai no texto do atendimento aberto.
- **FR-4** Apelido NÃO dá acesso a dado sensível. Quem diz só o nome continua no nível de identificação atual
  (`identificacao.md`, "Níveis de identificação").
- **FR-5** Cliente identificado por apelido segue a regra de duplicata de atendimento (T-478), sem exceção.
- **FR-6** Cadastro inicial: Solar dos Ipês e Ipês (torre Ipês), Palmeiras (torre Palmeiras), cliente Parque das
  Castanheiras. O id do cliente vem do Gestor, lido pela ponte somente leitura; não se inventa.

## Fora de escopo

- Apelido de pessoa (contato), que já tem fila própria (`ContatosDoGestor`).
- Escrever o apelido no cadastro do Gestor.

## Decisões do clarify (17/12/2026, "seguir as recomendações")

1. **Onde guarda:** tabela nova no Matriz, `suporte_cliente_apelidos`, migração aditiva.
2. **Quem edita:** tela de Admin na área do suporte. O comando artisan fica só como apoio ao cadastro inicial.
3. **Complemento:** opcional.
4. A "segunda correção" do pedido de 16/12 **não chegou**; segue em aberto e não bloqueia esta spec.
