# Plano: apelido de cliente para o Pedro

Spec: `spec.md` (decisões do clarify de 17/12/2026). Nada implementado.

## Constitution Check
Aditivo, sem apagar dado; migração só cria tabela; regra de duplicata (T-478) e níveis de identificação
(`identificacao.md`) ficam como estão; teste sem nome real de cliente. Sem violação identificada — conferir
`docs/constitution.md` ao executar a T1.

## Dados
Tabela `suporte_cliente_apelidos`: `id`, `gestor_cliente_id` (int, índice), `apelido` (string), `apelido_chave`
(string, **única** — texto normalizado sem acento/caixa; garante FR-1 "o mesmo texto não aponta para dois
clientes"), `complemento` (string nullable), timestamps. Modelo `SuporteClienteApelido`.

## Busca (FR-2, FR-4, FR-5)
`DiretorioGestor` ganha `apelidos()` (um `pluck` por instância, como o retrato) e `indice()` passa a incluir o
apelido como mais um item de `nomes` do cliente cujo `id` = `gestor_cliente_id`.
- Apelido de **uma palavra** ("Ipês"): só casa se o texto for exatamente ele (sem a tolerância de `parecida`),
  senão traria cadastros de nome parecido.
- Apelido com várias palavras ("Solar dos Ipês"): mesma regra dos nomes.
- Nada muda em `atendidos()`/acesso sensível: apelido só ajuda a achar o cliente.
- Cliente achado por apelido segue o caminho de `candidatosPorNome`; a duplicata de atendimento já é do
  `modoNoGestor`.

## Pedido do Pedro (FR-3)
`Contexto.php`: para o cliente em foco, linha "quem diz <apelido> fala de <complemento>" quando houver
complemento. Mudança mínima, em trecho separado do que outra sessão já alterou no arquivo (commit parcial).
No texto do atendimento aberto (`pedirNoGestor`), acrescentar o complemento do apelido usado.

## Tela (história 3)
Rotas `suporte/whatsapp/apelidos` (listar, criar, editar, apagar) em `routes/web.php`, controller próprio,
view Blade no padrão das telas do suporte. Guarda: a mesma de administração do suporte — **conferir qual
middleware as telas de admin do suporte usam** antes de decidir (T1); não criar permissão paralela.
Validação: apelido obrigatório, único pela chave, `gestor_cliente_id` existente no retrato.

## Cadastro inicial (FR-6)
Seeder **não** (CLAUDE.md: dado de produção vai em migração ou comando). Comando
`suporte:apelido {cliente_id} {apelido} {--complemento=}`; o Felipe (ou eu, pela ponte somente leitura) lê o id
do Parque das Castanheiras no Gestor e cadastra Solar dos Ipês e Ipês (torre Ipês) e Palmeiras (torre
Palmeiras). O id não se inventa.

## Riscos
- Apelido curto genérico ("Centro") casando com texto comum: mitigado pela regra de palavra única exata, mas
  vira falso positivo se o porteiro a disser em outro sentido; a tela deve avisar.
- Cache de `DiretorioGestor` por instância: apelido novo vale na próxima conversa.
