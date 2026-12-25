# Changelog — AlfaMatriz

## AlfaMatriz — 25/12/2026 — Manutenção e atualizações refeita (em Rust, sem tag)

### Novidades

- **Tecnologia nova:** a tela saiu do PHP e roda em Rust, com os mesmos dados,
  login e permissões. Se a tela nova sair do ar, a antiga abre no lugar.
- **Erros:** clicar abre a mensagem inteira, e os erros novos aparecem sozinhos.
- **Programadas:** botão "Marcar janela" e atalho "Abrir na Agenda".

### Melhorias

- **Erros por sistema:** botão com o número de erros e barras da última semana;
  os sistemas sem erro ficam numa linha só.
- **Ignorar e voltar a vigiar** na própria tela.
- **Menu e links antigos** abrem a tela nova.

### Correções

- **Tarefas, Agenda e Monitor:** recarregar ou fechar a página no meio de uma
  leitura podia prender uma conexão com o banco.

## AlfaMatriz — 25/12/2026 — Monitor refeito (em Rust, sem tag)

### Novidades

- **Tecnologia nova:** o Monitor saiu do PHP e roda em Rust, com os mesmos
  números, login e permissões. Se a tela nova sair do ar, a antiga abre no lugar.
- **Alerta ao vivo:** o alerta que chega do AlfaMonitor aparece sozinho.

### Melhorias

- **Acesso:** a busca e o filtro de aparelhos funcionam na hora, sem "Filtrar".
- **Abas:** voltar a uma aba já aberta mostra os dados na hora.
- **Relatório impresso:** folha deitada, fundo claro e todas as colunas.
- **Menu e links antigos** do Monitor abrem a tela nova.

## AlfaMatriz — 25/12/2026 — Tarefas e Agenda refeitas (em Rust, sem tag)

### Novidades

- **Tecnologia nova:** Tarefas e Agenda saíram do PHP e rodam em Rust, com o
  mesmo login, as mesmas permissões e os mesmos dados. Se a tela nova sair do
  ar, a antiga abre no lugar.
- **Agenda:** arrastar para mover, puxar a borda para estender horas ou dias,
  Option ou Alt para duplicar, e Desfazer.
- **Tarefas:** painel ao lado do quadro, busca em lista, filtros por rosto e
  cor, e a última mensagem da conversa no card.

### Melhorias

- **Mais rápido:** medido na produção, o quadro aparece em 0,27 segundo (antes,
  0,66) e baixa 6,5 vezes menos dados.
- **Ao vivo:** o que um colega muda aparece sem recarregar.
- **Card com a cor da prioridade** e duração em horas e minutos, como 2h45.
- **Menu, avisos do sino e links** de tarefa e da Agenda abrem as telas novas.

## AlfaMatriz — 04/12/2026 — Conversas: lidas e não lidas (v2026.12.04.3, T-715)

### Novidades

- **Não lidas:** a lista de conversas agora tem uma aba só com as que você ainda
  não leu.
- **Marcar todas como lidas:** limpa os avisos de uma vez. As perguntas para
  você continuam marcadas até você responder.

## AlfaMatriz — 04/12/2026 — Quadro de tarefas novo, com conversas (v2026.12.04.2, T-715)

### Novidades

- **Conversas das tarefas:** cada tarefa tem a sua conversa, no canto da tela.
  Para perguntar a alguém, digite @ e escolha a pessoa.
- **Nova tarefa:** agora pergunta quem pediu e o prazo combinado com o cliente.
- **Tutorial:** abre sozinho na primeira vez e mostra o que mudou. Para rever,
  use o "?" do quadro.

### Melhorias

- **Tarefa aberta:** cada dado muda com um clique, sem Editar nem Salvar. A tela
  também mostra o próximo passo e o histórico.
- **Quadro mais limpo:** os filtros ficam guardados em um botão.

## AlfaMatriz — 30/11/2026 — "Renovar licença" mantém a licença em vigor na tela (v2026.11.30.1, T-657)

### Correção

- **Clientes — Renovar licença:** no AlfaHealth e no AlfaJornada, a renovação
  começa só quando a licença atual termina. Até agora, logo depois de
  "Renovar", a tela passava a mostrar essa renovação futura no lugar da licença
  em vigor, e Suspender e Reativar agiam sobre a licença errada até a
  sincronização seguinte. Agora a tela continua mostrando a licença em vigor e
  avisa: "Renovação agendada: começa quando a licença em vigor terminar
  (período)". No AlfaGym, onde a renovação vale na hora, nada muda.

## AlfaMatriz — 17/11/2026 — Cobrança de revendas volta a abrir com boleto emitido (v2026.11.17.1, T-622)

### Correção

- **A tela Cobrança de revendas voltou a abrir quando há boleto emitido.**
  Desde que a primeira cobrança ganhou boleto, a tela dava erro para quem
  cobra, porque o sistema não lia como data o dia em que o boleto foi emitido
  e conferido. Agora ela abre normalmente e mostra, em cada cobrança com
  boleto, quando ele foi emitido e quando foi conferido.

## AlfaMatriz — 06/11/2026 — A confirmação da Central de IA não trava mais (v2026.11.03.4, T-566)

### Correção

- **A confirmação da Central de IA não trava mais.** Quando alguém digitava
  o código de confirmação, na tela ou no Telegram, no mesmo instante em que a
  máquina perguntava se o código já tinha chegado, o banco podia cancelar uma
  das duas operações. Agora as duas seguem a mesma ordem e não se atrapalham.
  Nada se perdia: a máquina tentava de novo sozinha logo depois.

### Acompanhamento

- Em produção desde 03/11/2026 às 16:15 (versão v2026.11.03.4).
- 06/11: log conferido nas duas versões do servidor, de 03/11 a 06/11. O erro
  não voltou; a única ocorrência foi a de 03/11 às 06:57, antes da correção.

## AlfaMatriz — 06/11/2026 — Licenças com permissão própria (v2026.11.06, T-582)

### Novidade

- **Licença ganhou permissão própria, separada do cadastro de clientes.**
  Antes, para liberar, renovar, suspender ou reativar a licença de um
  cliente, era preciso poder editar o cadastro inteiro dele. Agora há a
  permissão "Licenças": liberar e renovar (as ações que levam valor) ficam
  numa ação, suspender e reativar em outra. Quem já fazia isso continua
  fazendo.
- **Perfil novo: "Financeiro – Licenças".** Quem tem esse perfil libera,
  renova, suspende e reativa licenças do AlfaGym e do AlfaControl, mas só
  consulta clientes, sistemas e revendas, sem editar nem apagar cadastro.
- O aviso no sino "cliente aguarda liberação de licença" passa a ir para quem
  pode liberar licença, inclusive quem tem o perfil novo.

## AlfaMatriz — 01/11/2026 — Central de IA: painel da aba Business com metade das consultas (v2026.11.01.1)

### Melhoria

- **O painel da Central faz menos trabalho a cada atualização.** Para mostrar
  a última atividade de cada projeto, ele consultava o banco uma vez por
  projeto, a cada 5 segundos. Agora faz uma consulta só para todos. Na cópia
  local, com 34 projetos, as consultas do painel caíram de 64 para 31 e o
  tempo, de cerca de 60 ms para cerca de 42 ms. A última atividade mostrada
  continua a mesma.
- **Ainda não é a causa da demora ao abrir os chats.** Essa diferença é
  pequena demais para explicar a espera de 01/11. A medição em produção
  continua pendente.

## AlfaMatriz — 26/10/2026 — Orçamentos: novo modelo VixHouse do PDF para propostas de sistema (v2026.10.26.3, T-506)

### Novidade

- **As propostas de sistema saem no novo modelo VixHouse.** O PDF do
  orçamento ganhou o desenho da proposta conceito da Inove: capa marinho com a
  marca VixHouse, uma página por assunto, telas do sistema com selo de tela
  ilustrativa e, no fim, o parecer do cliente com a assinatura só como Diretor
  Comercial. Todo orçamento novo de sistema já nasce nesse modelo. Cartões NFC
  continuam no modelo clássico.
- **O modelo pode ser trocado no editor.** O campo "Modelo do PDF" fica em
  Comercial › Orçamentos, no editor do orçamento, e alterna entre VixHouse e
  Clássico VixCard.
- **Nenhum orçamento antigo mudou.** Os orçamentos que já existiam continuam no
  modelo clássico, para nenhum PDF já enviado mudar de cara sem alguém pedir.

## AlfaMatriz — 26/10/2026 — VixOrganize: proteção do endereço do conector reforçada (v2026.10.26.2, T-507)

### Segurança

- **O conector do VixOrganize nunca aceita endereço interno em produção.** Ao
  ligar o conector em Secretário › Configurações, o Matriz só aceita endereço
  https de servidor público. Ele recusa http, endereço da rede interna, o
  próprio servidor e endereço com usuário embutido. Essa proteção já valia no
  ar. Agora ela também não pode ser desligada em produção nem por um ajuste de
  teste esquecido, e os testes automáticos passaram a conferir isso sempre.

## AlfaMatriz — 23/10/2026 — Monitor: falha passageira da busca de alertas não vira mais Bug (v2026.10.23.2, T-482)

### Correção

- **Uma falha isolada da busca de alertas do AlfaMonitor deixou de abrir Bug
  no quadro.** De hora em hora o Matriz busca no AlfaMonitor os alertas que
  não chegaram. Em 22/10, com a rede do servidor instável, essa busca falhou
  uma vez e o vigia abriu uma tarefa sem dizer a causa. Agora a falha
  passageira fica só como aviso no log, já com o motivo. Se falhar 3 horas
  seguidas, o vigia abre a tarefa dizendo o porquê. Nenhum alerta se perde:
  a rodada seguinte busca o que faltou.

## AlfaMatriz — 22/10/2026 — Suporte: registro de atendimento com resumo longo (v2026.10.22.3, T-481)

### Correção

- **O Pedro voltou a registrar atendimentos com resumo longo.** Quando o
  resumo do atendimento passava do tamanho do título, o registro não era
  gravado e não aparecia em Suporte › Base para confirmar. Agora o título é
  cortado com "…" e o registro entra normalmente.

## AlfaMatriz — 21/10/2026 — Suporte: a base do Pedro mora no Matriz e aprende com os atendimentos (v2026.10.21.11, T-476)

### Novidades

- **Nova aba Suporte › Base do suporte.** A equipe escreve notas de
  procedimento, conhecimento, empresa e de cliente, e acha qualquer uma pela
  busca (vale o começo da palavra: "fech" acha "portão não fecha").
- **O Pedro consulta a base** antes de responder, buscando só o que interessa
  à conversa: as notas do cliente e as de problemas parecidos. Cada resposta
  mostra as notas que ele usou.
- **Os atendimentos alimentam a base.** Ao fim de cada atendimento, o Pedro
  propõe um registro (número AT-AAAAMMDD-N) com o relato do cliente, o que foi
  verificado e a solução. Ele fica em "Registros a confirmar" e só entra na
  base quando alguém confirma.

### Quem decide

- Confirma o registro quem atendeu a conversa, o Felipe ou um administrador.
  Se o Pedro resolveu sozinho, qualquer pessoa do suporte confirma.
- Procedimento, conhecimento e empresa nascem como rascunho: o Pedro só cita
  como possibilidade. Passam a valer como instrução depois que o Felipe ou um
  administrador clica em "Validar". Se outra pessoa mudar uma nota validada,
  ela volta a rascunho.

## AlfaMatriz — 21/10/2026 — Central de IA para o time todo (v2026.10.20.1, T-374)

### Novidades

- **Cada pessoa conecta a própria máquina.** Em Ajustes da Central › Minhas
  máquinas, você gera um comando, cola no terminal e pronto: funciona no
  Windows (WSL), no Linux e no Mac. A mesma tela mostra as máquinas
  conectadas, avisa quando uma sai do ar e desconecta na hora.
- **No Windows, a Central fica no ar sozinha.** Fechar o Ubuntu não desliga
  mais a máquina, e ao entrar no Windows ela volta em até um minuto, sem
  abrir janela.
- **Bots do Telegram de cada pessoa.** O bot da conversa é cadastrado em
  Ajustes › Telegram, com o passo a passo do @BotFather. O bot do código de
  confirmação fica só na sua máquina e nunca passa pelo servidor.
- **Nada preso a um computador.** Memória, agenda pessoal, painel de
  andamento e regras de método viraram opções de cada pessoa nos Ajustes. A
  agenda da Central passa a ser a Agenda do AlfaMatriz.
- **Administração pela tela.** Quem tem os perfis Administrador e Central de
  IA libera as contas e define os limites de uso. Conta nova começa
  bloqueada até ser liberada.

## AlfaMatriz — 20/10/2026 — Sincronização dos sistemas mais firme e mais fácil de investigar (v2026.10.20.5, T-412)

### Novidades

- **Um CNPJ repetido não derruba mais a sincronização inteira.** Quando um
  sistema manda para uma revenda um CNPJ que já é de outra revenda do Matriz,
  a sincronização parava ali, e os sistemas seguintes ficavam sem atualizar.
  Agora ela mantém o CNPJ que já está no Matriz, atualiza o resto da revenda
  e segue para os outros sistemas.
- **As revendas não se juntam sozinhas.** O Matriz não decide por conta
  própria que duas revendas são a mesma empresa. O conflito fica registrado
  para alguém conferir e resolver no cadastro.
- **Quando um sistema falha, o motivo fica registrado.** Se um sistema não
  responde na sincronização, o registro do Matriz guarda qual foi e por quê
  (por exemplo, "AlfaControl respondeu 522"). Antes ficava só a marca de que
  a sincronização tinha falhado, e a causa se perdia.

## AlfaMatriz — 18/10/2026 — Nenhum alerta do AlfaMonitor fica para trás (v2026.10.18.2, T-399)

### Novidades

- **Os alertas que não chegaram agora são recuperados.** O monitor tenta
  entregar cada alerta ao Matriz por cerca de 9 horas e depois desiste.
  Agora, a cada hora, o Matriz pergunta ao monitor o que foi enviado desde o
  último alerta conferido e grava o que faltar. Isso cobre o Matriz fora do
  ar por muito tempo e também o envio do monitor parado com o Matriz no ar.
  Na primeira rodada em produção, 252 alertas que não tinham chegado foram
  recuperados.
- **Sem alerta em dobro.** O que já tinha chegado é reconhecido e fica de
  fora. A volta continua ligada à queda dela, com o tempo que ficou fora.
- **Até 7 dias para trás.** O monitor guarda os alertas por 7 dias. O que
  passou desse prazo não se recupera.
- **Listas do Monitor mais confiáveis.** Se a lista muda enquanto a tela
  busca as páginas, a busca recomeça do início. Se continuar mudando, a tela
  avisa, em vez de mostrar um item repetido ou deixar um de fora.

## AlfaMatriz — 17/10/2026 — O AlfaMonitor agora dentro do Matriz (v2026.10.17.12, T-394)

### Novidades

- **Novo item "Monitor" no menu.** Sete telas mostram o que o AlfaMonitor
  está vendo, sem sair do Matriz: Geral, Acesso (catracas e leitores do
  AlfaControl e do AlfaGym), Servidor, Clientes, Página do cliente,
  Incidentes e Relatórios. Elas servem só para consulta. Reiniciar VPS,
  cadastros e avisos continuam no próprio monitor, e rede, sondas e câmeras
  ficam de fora.
- **Alertas recebidos.** Em Incidentes, a visão "Alertas recebidos" mostra
  cada queda e cada volta que o monitor avisou: o que está fora agora, há
  quanto tempo, e o histórico com filtros. Alerta repetido não aparece duas
  vezes, e alerta que chega fora de ordem não bagunça a situação atual.
- **Os avisos continuam saindo só do monitor.** O Matriz não manda Telegram,
  não toca o sino e não abre tarefa por causa desses alertas.
- **Assinaturas da Hostinger com permissão própria.** A tabela de
  vencimentos da Hostinger aparece só para o Administrador.
- **Listas grandes em páginas.** Incidentes e Clientes mostram 50 por
  página. A visão "Por cliente" mostra a lista inteira. Se o monitor não
  responder, a tela mostra o último dado completo, com um aviso.

## AlfaMatriz — 10/10/2026 — Avisos do dia sem falha em dia cheio (v2026.10.09.1, T-331)

### Correções

- **Aviso do dia garantido.** Em dia com muitas despesas, receitas ou leads
  parados, o aviso das 08:00 podia falhar, e ninguém recebia os lembretes
  daquele dia. Agora a lista longa é encurtada com "…", e o total em reais
  continua aparecendo no fim.
- **Vale para todos os avisos do sino.** O mesmo cuidado protege os outros
  lembretes, como o de prazos das tarefas.

## AlfaMatriz — 09/10/2026 — Pergunta para quem você escolher (v2026.10.09, T-323)

### Novidades

- **Pergunta para quem você escolher.** Na conversa da tarefa, ao lado do
  botão Perguntar, agora aparece sempre a escolha de para quem vai a
  pergunta, já marcada com a pessoa de sempre (o responsável, ou quem
  conversou com você por último). Dá para trocar por qualquer pessoa do time,
  em qualquer etapa, e o aviso do sino vai para quem você escolheu.
- Quem não mexer na escolha continua mandando para a mesma pessoa de antes.

## AlfaMatriz — 08/10/2026 — Aviso na hora, com som (v2026.10.08.2, T-312)

### Novidades

- **Na hora.** O sino confere os avisos a cada 15 segundos, e continua
  conferindo mesmo com o AlfaMatriz em outra aba.
- **Com som.** Dois toques curtos quando chega algo que depende de você:
  tarefa direcionada a você, tarefa para você validar, pergunta para você ou
  resposta à sua, tarefa que voltou para correção, bloqueio da sua tarefa,
  convite de compromisso e o lembrete 30 minutos antes.
- **Comentários.** Comentário numa tarefa agora avisa o responsável, quem
  valida e quem abriu.
- **Desligar o som.** No alto-falante do painel do sino. A escolha vale para
  a sua conta, em qualquer computador.

## AlfaMatriz — 16/08/2026 — O "tenant zero" de um produto parava de ser revenda fantasma

Sistema multi-tenant recém-instalado costuma nascer com uma revenda de
fábrica pra si mesmo — no AlfaJornada, uma linha chamada "AlfaJornada", CNPJ
`00.000.000/0001-00`. O sincronizador levava essa linha pra Matriz como se
fosse um reseller de verdade, e cliente real que o produto tivesse deixado
preso nesse tenant zero (por engano, na origem) chegava até aqui vinculado a
ela em vez da revenda de verdade.

### Correções

- **Revenda com raiz de CNPJ toda zero não é mais sincronizada.** A Receita
  nunca atribui a raiz `00000000` a empresa nenhuma — é a marca segura de um
  documento sintético de seeder, não de reseller real.

## AlfaMatriz — 16/08/2026 — A licença de sistema por cliente vira contrato recorrente

Cobrar um cliente final pelo uso de um sistema (AlfaGym, AlfaControl,
AlfaJornada) exigia lançar a cobrança à mão todo mês. Não tinha como
esquecer sem que a revenda deixasse de ser cobrada.

### Novidades

- **`ClienteContrato`: a licença de sistema por cliente vira contrato de
  verdade**, com vigência (início/fim) — o fechamento mensal já existente
  passa a gerar a cobrança sozinho, uma por cliente, com a mesma trava de
  idempotência do fechamento por revenda.
- **A primeira cobrança respeita o dia do fechamento.** Cliente fechado até
  o dia 20 paga a primeira ainda dentro do próprio mês (vence no fim do
  mês); fechado do dia 21 em diante, a primeira cobrança rola pro mês
  seguinte.
- **Receita Recorrente e a projeção do Painel Financeiro somam os
  contratos por cliente.** O gráfico de Entradas x Saídas agora projeta
  meses futuros (não só o mês corrente) enquanto o fechamento ainda não
  rodou para eles.

### Correções

- **O motor de faturamento por revenda não cobra duas vezes o mesmo
  cliente.** Quem já tem `ClienteContrato` ativo sai da contagem agregada
  por volume — sem isso, a revenda pagaria pelo cliente duas vezes: uma no
  agregado, outra na cobrança individual dele.
- **Os filtros de período de Receitas e Despesas trocavam de mês só na
  aparência.** Clicar em "Mês anterior" ou "Próximo mês" sempre devolvia o
  mesmo período que já estava selecionado — o link usava a forma errada de
  combinar os filtros. O rótulo do período agora também mostra a data por
  trás (ex: "Este mês (16/08 – 31/08)"), pra ficar claro qual recorte está
  na tela sem precisar abrir o filtro.

## AlfaMatriz — 16/08/2026 — Receitas e Despesas ganham a gramática do Gestor.Alfa

As duas telas mostravam um total só, sem dizer onde o dinheiro estava
travado. E os filtros ficavam sempre abertos, competindo por espaço com a
própria lista que deveriam recortar.

### Novidades

- **Faixa de atraso por vencimento.** O que está em aberto se reparte em
  quatro faixas — a vencer, 1 a 15, 16 a 30 e mais de 30 dias — cada uma com
  barra proporcional ao total, em Receitas e em Despesas.
- **Seleção múltipla com baixa em massa.** Marcar vários títulos mostra a
  soma do que foi marcado e conclui todos com um clique só.
- **Atrasado e a vencer se distinguem à primeira vista**, com o prazo real
  (`atraso 26d`, `em 4d`) ao lado da data, sem precisar fazer a conta.
- **Filtro recolhível.** O painel de filtros nasce fechado a cada carga da
  tela — mais lista visível, menos formulário no caminho — e uma fileira de
  chips mostra sempre o que está realmente filtrado, com atalho para tirar
  cada um.
- **Busca ampla.** O campo Buscar agora alcança nome, CPF/CNPJ (mascarado ou
  não), razão social, valor e descrição de uma vez, tanto em Receitas quanto
  em Despesas.

## AlfaMatriz — 14/08/2026 — As miniaturas eram baixadas de novo a cada abertura

Abrir uma tarefa com prints anexados demorava — e demorava toda vez, não só na
primeira. O anexo sai por rota com sessão, para ficar atrás de login como o
resto do quadro, e com isso ele herdava a instrução de "não guardar" que vale
para as páginas do sistema. Nenhuma miniatura era reaproveitada: cada abertura
rebaixava todos os prints, um pedido completo por miniatura.

E a conta chegava toda de uma vez no pior momento, porque as figuras só começam
a ser pedidas quando o modal abre — que é exatamente quando se está olhando.

### Correções

- **A imagem já vista abre na hora.** O navegador de quem abriu passa a guardar
  o anexo, que nunca muda: cada envio grava um arquivo novo, e apagar apaga o
  arquivo junto.
- **A guarda é só no navegador de quem tem acesso**, nunca em cache de
  passagem — print e log de cliente continuam saindo apenas para quem tem
  sessão e permissão.

## AlfaMatriz — 14/08/2026 — O Salvar ficava preso em "Salvando…"

Depois de salvar uma tarefa uma vez, reabrir aquela mesma tarefa mostrava o
botão escrito "Salvando…" e sem responder ao clique. O mesmo acontecia no
"Nova tarefa" depois da primeira tarefa criada. Só saía recarregando a página.

### Correções

- **O Salvar volta ao normal quando o envio termina.** O botão se tranca no
  primeiro clique de propósito — é o que impede o clique duplo de publicar o
  comentário duas vezes —, e passou a destrancar sozinho no fim.
- **Inclusive quando o envio é recusado.** "Alguém já moveu esta tarefa"
  deixava o modal aberto e sem botão nenhum para tentar de novo, que é
  justamente a hora em que ele faz falta.

## AlfaMatriz — 13/08/2026 — O print entra junto com a tarefa, e não depois dela

A seção de anexos só existia depois de salvar. Quem abre uma tarefa quase
sempre está olhando para o print que a motivou — e ter de gravar primeiro para
anexar em seguida transforma isso num segundo gesto, que se deixa para depois.
O resultado era a tarefa nascer descrevendo por escrito o que já estava na tela
de quem a abriu.

### Novidades

- **A nova tarefa aceita imagem e arquivo antes de existir.** A mesma seção de
  sempre, com a mesma cara: figura vira miniatura, log e planilha viram linha
  com nome e tamanho. Print cola com Ctrl+V ali mesmo, sem a tarefa aberta.
- **Os arquivos viajam no mesmo envio que cria a tarefa.** Não é gravar e
  anexar em seguida: se fossem dois passos, uma falha no segundo deixaria a
  tarefa gravada e a prova perdida.
- **Dá para tirar um da lista antes de salvar** — nada foi para o servidor
  ainda, então remover é só remover.
- **Até três anexos na criação**, que é o mesmo teto de cada envio da tarefa já
  aberta. Antes de ela existir não há segunda leva; do quarto em diante, a tela
  diz para anexar com a tarefa aberta em vez de recusar em silêncio.
- **Arquivo recusado recusa a criação inteira**, com o texto todo ainda no
  lugar para corrigir e reenviar. A alternativa seria a pior das duas: a tarefa
  fica, o anexo some, e ninguém é avisado.

## AlfaMatriz — 13/08/2026 — A cópia diária passou a levar os anexos junto

O banco guarda o *caminho* de cada anexo, nunca o arquivo em si. A cópia diária
levava só o banco — e restaurá-la devolveria a linha da cobrança sem o PDF, com
a tela respondendo "arquivo não encontrado" para um anexo que o sistema jura
existir. Enquanto anexo era só print de tarefa, dava para conviver; desde que a
tarefa passou a aceitar log, planilha e PDF, e a cobrança e a conta a pagar
passaram a ter os seus, o que ficava de fora da cópia deixou de ser detalhe.

O servidor inteiro já tinha cópia diária, e continua tendo. Mas recuperar um
anexo por ela significa restaurar a máquina toda — caro demais para o caso
comum, que é um arquivo apagado por engano.

### A cópia de segurança

- **Os anexos entram na cópia diária**, ao lado do banco: PDF de cobrança e de
  conta a pagar, arquivo de tarefa e marca de sistema. Sete dias de histórico,
  o mesmo que o banco já tinha, e as duas séries são podadas pela mesma régua —
  para que cada cópia do banco encontre os anexos da mesma data.
- **Dá para restaurar só uma das metades.** O caso comum não é perder o
  servidor inteiro, é perder um lado só: recuperar um anexo apagado por engano
  não deveria custar jogar fora o banco de hoje.
- **Restaurar anexo não apaga o que chegou depois.** Os arquivos da cópia
  voltam por cima dos que estão lá, e nada é limpo antes — quem recupera um
  anexo perdido não perde junto os que foram enviados desde então.

## AlfaMatriz — 13/08/2026 — A tarefa passou a aceitar o log, e não só o print

A galeria de imagens saiu de manhã e a tarde mostrou o resto do caso: o log do
erro, a planilha que o cliente mandou, o PDF do boleto. São a mesma coisa que a
captura — a prova que o texto da tarefa não dá — e estavam de fora só por não
serem figura, que nunca foi a razão pela qual se anexa alguma coisa.

### Novidades

- **A galeria virou "Anexos"** e passou a aceitar PDF, texto, log, CSV e
  planilha do Excel, além das imagens. Tudo na mesma seção, porque quem anexa
  não distingue os dois no gesto: a figura continua saindo como miniatura, e o
  arquivo vira uma linha com nome e tamanho.
- **Colar com Ctrl+V passou a valer para qualquer arquivo**, não só para print:
  copiar um `.log` no gerenciador de arquivos e colar na tarefa aberta é o mesmo
  gesto.
- **O teto por arquivo subiu de 2 MB para 12 MB.** Imagem grande o navegador
  encolhia; log e planilha não têm como ser encolhidos, e era esse o motivo de o
  limite ter de subir junto. Efeito colateral bem-vindo: quase todo print agora
  sobe intacto, sem passar pela redução que borrava texto.
- **O selo do card virou um clipe** e conta os anexos todos, sem separar por
  tipo — a distinção não muda nada de fora do card.

### Segurança

- **O disco de anexos deixou de ser servido direto pelo endereço público.** Ele
  ficava pendurado num endereço aberto por um symlink que toda publicação
  recriava, e por ali qualquer anexo — de tarefa, de cobrança e de conta a pagar
  — era legível por quem adivinhasse o nome do arquivo, sem sessão nenhuma. O
  código já dizia que o arquivo só sai por rota autenticada; agora é verdade.
- **O nome com que o arquivo é gravado passou a vir do conteúdo**, e não do nome
  que o navegador enviou. Quem envia deixa de escolher como o arquivo se chama
  dentro da pasta publicada.
- **Anexo que não é imagem é entregue como download**, e nunca aberto dentro da
  página. Só figura precisa ser exibida embutida, e restringir isso agora impede
  que ampliar a lista de tipos um dia vire hospedagem de página no sistema.

## AlfaMatriz — 13/08/2026 — A tarefa passou a poder mostrar, e não só descrever

"O botão saiu do lugar" é uma frase que só quem viu a tela entende. Na revisão,
descrever um defeito por escrito custava idas e voltas que uma captura encerra
de uma vez — e o quadro já contava as rodadas dessa conversa sem ter como
encurtá-la.

### Novidades

- **A tarefa ganhou galeria de imagens**, entre o checklist e a conversa. Vale
  para a tarefa inteira, na ordem em que as imagens chegaram: a primeira costuma
  ser "era assim" e a segunda, "ficou assim".
- **Colar com Ctrl+V anexa o print direto**, com a tarefa aberta — sem salvar em
  arquivo antes. O que a área de transferência entrega sem nome vira
  `captura-AAAA-MM-DD-HHMMSS`, para três prints colados não virarem três
  legendas idênticas.
- **Anexar não descarta o comentário que está sendo escrito.** A imagem sobe sem
  recarregar a tela, e o texto continua onde estava — que é o caso de sempre:
  cola-se o print no meio da frase que o explica.
- **Print de tela cheia entra mesmo assim.** Acima do teto, o navegador reduz
  antes de enviar; o arquivo que já cabe sobe intacto, byte a byte, para não
  borrar o texto de um print que não tinha problema nenhum.
- **O card conta as imagens** no rodapé, ao lado dos selos de checklist e
  comentários, sem ficar mais alto. O histórico abre a galeria em leitura para
  as tarefas encerradas — inclusive as que só tinham imagem e nenhum comentário.

### Melhorias

- **Quem anexou apaga o que anexou.** Mesma regra do comentário, e não a do
  checklist: o item é combinado do time, mas a imagem é o que alguém mostrou
  para sustentar um argumento.
- **A imagem sai por rota autenticada**, e não pelo endereço público do disco —
  ela mora lá por uma razão de publicação, não porque a captura de um defeito
  deva ser pública. Revenda continua sem alcançar nada do quadro.
- **A imagem sobrevive à saída de quem a anexou** e morre junto com a tarefa: a
  legenda passa a dizer "Autor removido" e a prova fica.

## AlfaMatriz — 13/08/2026 — O sistema passou a lembrar quem fez o quê

Até aqui o painel respondia bem a "como está" e não tinha como responder a "como
estava, e quem mudou". O valor mensal de um cliente cai pela metade e não há
consulta que devolva o valor anterior — ele deixou de existir no instante do
salvamento. Uma conta ganha perfil de administrador e a tela passa a mostrar
apenas o resultado, nunca quando nem por decisão de quem.

### Novidades

- **Toda mudança de cadastro e de financeiro passa a deixar linha.** Clientes,
  revendas, produtos e tiers, receitas, despesas, contas fixas, caixa, leads e
  cadastros auxiliares: quem mexeu, quando, e o valor de antes ao lado do de
  depois, campo a campo.
- **A exclusão guarda a última cópia do que havia.** O registro sai da lista e a
  linha de auditoria continua trazendo o cadastro inteiro — é a única
  testemunha do que foi perdido.
- **O acesso ao painel também é registrado:** entrada, saída, senha recusada e
  bloqueio por tentativas em sequência, com o IP. A senha digitada não é gravada
  em lugar nenhum — nem em texto, nem em hash.
- **Mudança de permissão deixa rastro próprio.** Trocar os perfis de uma conta e
  mexer na grade de um perfil aparecem com os nomes de antes e de depois. Nada
  disso passa pelo caminho comum de gravação, e sem registro explícito seriam as
  duas mudanças mais consequentes do painel e as únicas invisíveis.
- **O que sai do sistema sem alterar cadastro também conta:** download de anexo
  de receita e de despesa, geração do faturamento do mês, provisionamento de
  revenda e cada operação de licença — liberar, renovar, bloquear e desbloquear.
- **Tela de Auditoria, no menu Sistema.** Filtra por pessoa, área, ação e
  período, e abre o antes/depois de cada linha sem sair da lista.
- **Histórico dentro do próprio registro.** Cliente, receita, despesa e produto
  ganharam a linha do tempo no rodapé da tela — a pergunta "quem mexeu nisto?"
  nasce olhando para o registro, e não na tela de auditoria.

### Melhorias

- **A auditoria só se lê.** Não há tela, rota nem caminho de código que altere
  uma linha já gravada; a tentativa é recusada com erro, e não em silêncio.
- **O rastro guarda o nome de quem agiu, congelado.** A conta pode ser
  renomeada ou excluída depois, e a linha continua dizendo quem era — inclusive
  quando o e-mail da tentativa recusada nunca correspondeu a conta nenhuma.
- **A porta é estreita: só o administrador.** A mesma tela mostra receita,
  cliente, salário em despesa e mudança de permissão; pendurá-la numa permissão
  existente daria a visão do sistema inteiro a quem só tinha a de um pedaço. O
  histórico dentro do registro obedece à mesma regra — quem edita um cliente não
  passa a ver valores que nunca teve acesso a ver.

## AlfaMatriz — 13/08/2026 — O que a Alfa vende e o que a Alfa usa deixam de ser a mesma lista

A tela de Produtos e o quadro de tarefas perguntavam à mesma lista coisas
diferentes. Para o faturamento, "sistema" quer dizer produto comercializado —
tem cliente, tier de atacado e MRR. Para uma tarefa, "sistema" quer dizer o
sistema sobre o qual o trabalho é. A própria Matriz, a infra e o site não são
produto nenhum, então não estavam na lista: a tarefa deles nascia sem sistema e
sumia do filtro e da raia do quadro.

### Novidades

- **Sistema passou a ter natureza: Produto ou Interno.** Produto é o que a Alfa
  vende. Interno é o que a Alfa usa para trabalhar. Todo o catálogo de hoje
  entrou como Produto — nada mudou de lugar.
- **A tela de Produtos ganhou duas abas.** "Produtos" é a lista de sempre,
  ordenada por receita. "Sistemas internos" é uma lista própria, com
  responsável, versão e quantas tarefas estão abertas em cada um — sem MRR, ARR
  nem churn, que não existem para sistema interno.
- **Dá para cadastrar sistema pela tela.** Até aqui, sistema novo só entrava por
  seeder ou direto no banco. O botão do topo acompanha a aba: na de internos ele
  já abre o formulário sem os campos comerciais.
- **O sistema ganhou campo de marca no cadastro.** Envie um PNG, WEBP ou JPG de
  até 512 KB e ele passa a identificar o sistema no card de tarefa e nas listas.
  Até aqui o ícone só existia para os seis produtos cujas marcas vêm no
  repositório: qualquer sistema cadastrado pela tela — os internos, em especial
  — ficava nas iniciais do nome para sempre, porque pôr o arquivo no lugar
  exigia acesso ao servidor. Dá para trocar e para remover pela mesma tela.
  SVG não entra por aí: ele aceita script dentro e seria servido do mesmo
  endereço do painel.
- **A tarefa pode apontar para um sistema interno.** O select do quadro e o
  filtro passaram a oferecer as duas famílias, separadas — numa lista corrida,
  "AlfaMatriz" apareceria entre dois produtos como se também fosse vendido.

### Melhorias

- **Produtos ganhou "Licenças ativas" e "Preço médio por licença".** Os dois
  moravam numa segunda tela de catálogo que nenhum menu linkava — a tela saiu e
  os números vieram para onde as pessoas realmente olham. O preço médio divide
  o MRR só pelas licenças de produto ativo: produto aposentado já vale zero em
  cima, e contá-lo embaixo afundava a média sem nada ter mudado de preço.
- **Nome, versão e responsável do sistema passaram a ter campo.** Os três só se
  preenchiam no banco.
- **Sistema interno fica fora de tudo que fala de dinheiro:** faturamento,
  ranking do Comercial, ticket médio, preço médio, contagem de sistemas ativos e
  os selects de cliente, lead e cobrança. Um sistema de MRR zero no meio da
  comparação de receita baixaria as médias da casa inteira sem nada ter mudado
  de preço.
- **Produto que já tem cliente ou tier não vira interno.** A troca é recusada
  com a explicação na tela: tirá-lo do catálogo o removeria do faturamento sem
  aviso, e a revenda descobriria pelo boleto que não veio.

> O identificador (slug) se escolhe uma vez, no cadastro, e não muda depois: é
> por ele que a marca do produto aparece nas telas e que a sincronização acha o
> sistema. Trocá-lo mais tarde desfaria as duas amarras em silêncio.

## AlfaMatriz — 13/08/2026 — O card diz de que produto é a tarefa, e com quem ela está

O rodapé do card trazia as iniciais do responsável num círculo e o nome do
sistema escrito ao lado. Eram as duas informações certas nos dois lugares
errados: "JR" só quer dizer alguma coisa para quem já decorou de quem é, e o
nome do produto ocupava a única faixa com largura de sobra do card.

### Melhorias

- **O círculo do card passou a ser o ícone do sistema.** É a mesma marca que
  identifica o produto nas outras telas, e ela é reconhecida de relance, sem
  ler — é para isso que a marca existe. O nome do sistema continua no card:
  aparece ao parar o mouse sobre o ícone.
- **O nome de quem responde pela tarefa aparece escrito**, no lugar onde antes
  ficava o nome do sistema. Primeiro e último nome — só o primeiro empata duas
  Julianas do time —, e o nome completo aparece ao parar o mouse em cima.
- **Tarefa sem sistema fica com o círculo vazio e tracejado**, no mesmo lugar,
  em vez de emprestar a marca de outro produto. E tarefa sem responsável
  continua dizendo "Sem responsável" por extenso: a falta é afirmada, não
  deduzida de um espaço em branco.

> Nada mudou de tamanho no card, nem de posição: as duas informações apenas
> trocaram de vaga. A marca ganhou o lugar em que é lida por reconhecimento, e
> o nome da pessoa — que não tem símbolo equivalente — ganhou a largura de que
> precisava para caber inteiro.

## AlfaMatriz — 13/08/2026 — A tarefa passa a ter número, e é por ele que se acha

Para pedir uma tarefa a alguém era preciso descrever a tarefa inteira — "aquela
do boleto duplicado, do AlfaGym". O número existia desde sempre no endereço da
tarefa, mas não aparecia em lugar nenhum que se pudesse ler no quadro nem
digitar na busca.

### Novidades

- **Todo card mostra o número da tarefa**, antes do título. O mesmo número abre
  o cabeçalho do modal (`#128 · Em revisão · há 3h`) e a linha do histórico, que
  é onde se procura o que já saiu do quadro.
- **A busca acha pelo número**, com ou sem o "#" — quem copia do card leva o
  símbolo junto, quem ouviu o número no telefone digita só o número. Ela
  continua varrendo o texto ao mesmo tempo: "128" traz a tarefa 128 e também as
  que têm 128 escrito no título, no resumo ou nos comentários.

> É o número que a tarefa sempre teve — o mesmo do endereço dela na barra do
> navegador —, e não um contador novo. Dois números para a mesma tarefa
> divergiriam um dia, e ninguém saberia qual deles o outro lado quis dizer. Sem
> zeros à esquerda, que fixam uma largura que a milésima tarefa estoura.

### Correções

- **O resumo digitado no modal não era salvo.** O campo existe no formulário
  desde que o card passou a mostrá-lo embaixo do título, mas a rota descartava o
  que ele mandava: o texto era digitado, enviado e recusado em silêncio, e o
  modal reabria vazio. Agora grava. Apagar o texto de propósito apaga mesmo, e
  os envios que não têm o campo — a criação rápida no pé da coluna e o
  formulário de quem não faz triagem — mantêm o resumo que já estava lá, em vez
  de zerá-lo de passagem.

## AlfaMatriz — 12/08/2026 — Cadastrar quem usa o painel deixou de exigir SSH

Criar uma conta, desativar quem saiu ou corrigir um perfil errado passava por um
comando no servidor. Agora tem tela, e o acesso de quem saiu fecha de verdade.

### Usuários e permissões

**Nova tela, em Sistema › Usuários e permissões**, só para administradores. Ela
lista as contas com perfil, alcance e situação, e permite criar, editar,
redefinir senha, desativar e excluir.

A segunda aba mostra **o que cada perfil alcança**, recurso por recurso, com
ler, incluir, imprimir e excluir separados. Tirar um recurso de um perfil some
com o item do menu de quem o tem, na hora.

O perfil **Administrador não se edita** — ele é quem reabre esta tela. Se o
único administrador pudesse tirar "Usuários do sistema" do próprio perfil,
ninguém mais entraria aqui, ele inclusive, e a saída seria pelo servidor. Pelo
mesmo motivo, ninguém tira o próprio perfil de administrador, se desativa nem
se exclui.

### A senha nunca é escolhida por quem cadastra

Não há campo de senha no formulário, e a ausência é a decisão: campo de senha
costuma produzir a mesma senha para o time inteiro. O sistema gera uma senha
forte, mostra **uma única vez** para ser repassada, e pede que a pessoa escolha
a dela no primeiro acesso.

Ela não fica guardada em lugar nenhum em texto claro e não reaparece se a
página for recarregada. Perdida antes de ser entregue, o caminho é gerar outra —
o que é melhor do que existir um canto do sistema onde senhas em claro esperam
alguém abrir.

### Perfil Comercial

**Novo perfil para quem vende**: funil de vendas, clientes e revendas. Sem
excluir em nenhum dos três — apagar lead, cliente ou revenda desfaz histórico de
funil e de faturamento.

Ele não vê painel nenhum, e isso é a razão de o perfil existir: o mais próximo
era Operação, que traz junto o Centro de Controle — onde a primeira fileira é
**Saldo em caixa** e **Receita recorrente**. Quem vende entra direto no Funil de
Vendas.

### Correções

- **Toda caixa de seleção marcada aparecia desmarcada no tema claro.** O tique
  era branco sobre fundo branco: o "Lembrar-me" do login, o "Revenda ativa" do
  cadastro de revenda e qualquer outra caixa do painel mostravam-se vazias mesmo
  estando marcadas. No tema escuro o defeito não aparecia, que é por que durou.
- **A marca no topo da barra lateral levava alguns perfis a um "sem
  permissão".** Ela apontava sempre para o Centro de Controle; agora leva cada
  pessoa à tela inicial dela. O mesmo valia para quem digitava o endereço do
  painel direto no navegador.

> **Duas mudanças de comportamento que valem atenção.** **Conta desativada agora
> bloqueia de verdade** — o campo existia e não era consultado em lugar nenhum,
> então desativar alguém não fechava acesso nenhum. Agora o login recusa com
> mensagem própria e a sessão de quem já estava dentro cai no clique seguinte.
> E **quem entra com uma senha recebida de outra pessoa troca antes de usar o
> painel**, inclusive contas que já existiam e nunca trocaram a inicial.

### Ainda vai precisar de ajuste

Os perfis e o alcance de cada um foram desenhados a partir do uso de hoje, e
esta é a primeira vez que a grade inteira fica visível numa tela. É esperado que
apareçam recortes faltando e permissões sobrando conforme cada área for usando —
alguém que precisa ver uma tela e não vê, ou o contrário.

**Ajustes pontuais em perfis e permissões vêm nas próximas semanas.** A diferença
é que agora eles se fazem pela tela, na hora: não dependem mais de alterar código
nem de subir versão. Se algo estiver apertado ou largo demais para o seu trabalho,
avise — é ajuste de minutos.

## AlfaMatriz — 12/08/2026 — Entradas e saídas passam a ser o caixa, e a receita bate entre as telas

### Correções

- **"Receita recorrente" mostrava valores diferentes no Financeiro e no Centro
  de Controle.** O Centro de Controle passou a exibir a receita contratada
  enquanto o mês não é fechado; o Financeiro continuou somando só o que já
  virou cobrança. No mesmo dia, na mesma competência, um dizia R$ 99,00 e o
  outro R$ 0,00. Agora os dois saem do mesmo cálculo, e o Financeiro também
  avisa quando o número é contratado. A projeção anual acompanha, em vez de
  multiplicar um zero por doze.
- **"Entradas do mês" e "Saídas do mês" agora são o caixa.** Elas contavam
  títulos baixados, enquanto o "Saldo em caixa" ao lado vinha do
  extrato — e não havia como fechar "saldo anterior + entradas − saídas"
  olhando a tela. O gráfico de seis meses passou a sair da mesma fonte, então
  o último mês dele é exatamente o número dos cards.

### Novidades

- **Os cards do Financeiro ganharam minitendência**: receita recorrente, saldo,
  entradas e saídas. A curva não aparece quando seria uma reta no zero.

> **Duas mudanças de comportamento que valem atenção.** Um título marcado como
> pago **sem conta financeira escolhida** não move o caixa — e deixou de contar
> como entrada. E o saldo inicial lançado ao cadastrar uma conta aparece como
> entrada do mês em que foi lançado, porque é dinheiro que entrou na conta.

## AlfaMatriz — 12/08/2026 — Em testes guardava dois portões, e perguntar virava bloqueio

O quadro de tarefas mudou de forma. Duas colunas saíram, três entraram, e a
conversa sobre uma tarefa passou a ter dono da vez.

### As seis etapas

**"Em testes" se abriu em três: Em revisão, Em staging e Pronta p/ produção.** A
etapa única guardava dois portões diferentes — o admin lendo o código de um PR e
o dev validando o que já subiu ao staging. Cada um tem outro revisor, outro
artefato e outro jeito de falhar; juntos no mesmo balde, o quadro não respondia
quem estava esperando quem.

**"Pronta p/ produção" é coluna porque a bola troca de mão ali.** É o único ponto
em que o trabalho sai do dev e vai para o admin subir a tag. O critério vale para
o quadro inteiro: uma coluna só se justifica se muda quem está segurando a
tarefa.

**"Concluída" agora significa EM PRODUÇÃO.** Antes, concluir a partir de Em
testes marcava como pronta uma tarefa cujo código estava só no staging. Agora o
encerramento pede a versão que subiu (`v1.4.2`), e ela aparece no histórico — é
ela que responde "desde quando o cliente tem isso", a pergunta que chega pelo
suporte.

Tarefa operacional continua fechando direto de Em andamento, sem PR, sem staging
e sem versão: exigir tag de um telefonema só ensinaria a preencher o campo por
obrigação.

### "Ajustes necessários" virou marca

A coluna tinha uma saída só — Em andamento, com o mesmo dono — e por isso nunca
respondeu à pergunta que uma coluna existe para responder. Ela também achatava
três reprovações diferentes numa só.

Agora reprovar devolve a tarefa direto para Em andamento com uma tarja que
**nomeia o portão**: *Voltou da revisão*, *Voltou do staging*, *Voltou da porta
da produção* — mais o motivo, que passou a ser obrigatório. Vindo do staging, o
texto do pedido avisa que o código **já está na main** e pergunta se é caso de
voltar a versão ou de corrigir seguindo em frente: a recuperação é materialmente
diferente de um PR reprovado.

### Perguntar na revisão

Dúvida durante a revisão não é impedimento nem correção, e agora tem lugar
próprio. Perguntar **publica o comentário e passa a vez** para o outro lado. A
tarefa não sai da etapa e não conta como travada — responder é rápido, e fingir
que ela saiu de circulação seria mentira.

- O card ganha uma tarja com quem deve a resposta, há quanto tempo, e a pergunta
- Responder abre o campo **no próprio card**, sem abrir a tarefa
- Quem tem perguntas esperando vê um contador no cabeçalho do quadro, que filtra
  ao ser clicado
- Na tarefa que ainda não tem outro lado — a sua, que ninguém comentou —, a tela
  pergunta a quem passar a vez

**A contagem de rodadas mede idas e voltas, não perguntas.** Cinco dúvidas
mandadas de uma vez são uma rodada; insistir sem ter recebido resposta é a mesma.
Na terceira, o quadro acende e sugere devolver para correção — três idas e voltas
costuma querer dizer que o PR está grande demais ou que a tarefa foi mal
especificada.

### O sino da sidebar

O sino deixou de ser enfeite. Ele avisa quando alguém perguntou, quando
responderam, e quando uma tarefa sua voltou para correção — com a rodada e o
tempo de espera. O painel lista o que aconteceu; o rodapé leva ao Centro de
Controle, que continua respondendo o que **exige ação**. São perguntas
diferentes: o sino conta o que mudou, a fila mostra o que está pendente.

### A tela de Tarefas

- **Seis colunas**, cada uma dizendo no cabeçalho o que examina — "PR · admin
  analisa", "na main · dev valida", "fila do admin · tag v*"
- **Colunas recolhem** e a escolha sobrevive ao F5, para quem trabalha numa etapa
  só
- **Bloquear e concluir viraram botões no card**, no lugar das duas faixas
  verticais que gastavam largura
- **O menu Mover** virou uma lista: um destino por linha, marcando os que pedem
  motivo antes do clique
- **Coluna vazia diz o que falta nela** — "Fila de triagem vazia", "Nenhum PR
  aberto" — e, sob filtro, "Nada no recorte"
- **A criação rápida chegou ao Backlog**, além de Aberta

### Correções

- **O modal da tarefa não tinha campo de Resumo.** O card mostra o resumo embaixo
  do título desde sempre, e a única forma de preenchê-lo era pelo banco.
- **O modal não dizia em que etapa a tarefa estava.** Agora o cabeçalho traz a
  etapa e há quanto tempo ela está lá, e os avisos de pergunta e bloqueio
  aparecem antes dos campos — eles explicam por que a tarefa está parada.
- **Excluir confirma em dois passos** e diz a diferença para cancelar. As duas
  palavras são sinônimas na cabeça de quem lê, e uma apaga o histórico que a
  outra existe para guardar.
- **O histórico mostra a versão** em que cada tarefa chegou à produção.
- **A busca do quadro passou a varrer sistema e responsável.** Quem digitava o
  nome do produto recebia zero resultado num quadro com seis cards dele.

> A publicação inclui atualizações do banco: as marcas de retorno e de conversa
> nas tarefas, a versão de produção, e a tabela de notificações. **Nenhuma tarefa
> existente mudou de etapa** — a conversão só age sobre tarefas nas etapas
> antigas, e não havia nenhuma.

## AlfaMatriz — 12/08/2026 — A ficha do produto, e curvas que só aparecem quando têm o que dizer

### Novidades

- **A tela de Sistemas ganhou a ficha do produto selecionado**, embaixo da
  lista: clientes ativos, receita de licença, preço médio, participação na
  base, a faixa de atacado que se aplica hoje e quais revendas o revendem. Os
  números já eram apurados a cada abertura da tela — faltava a tela mostrá-los.
  Clicar num produto da lista abre a ficha dele, e o endereço da página guarda a
  escolha: dá para mandar o link de um produto específico para alguém.
- **Agora dá para registrar desde quando uma revenda ou um produto existe.** É
  um campo novo nos dois cadastros. Até aqui o sistema só sabia o dia em que o
  registro foi criado aqui dentro — que, para tudo que veio na importação, é o
  mesmo dia para todo mundo.
- **Os cards do painel Comercial ganharam minitendência**, a linha miúda que
  mostra o caminho dos últimos meses.

### Sobre as minitendências

Uma curva só aparece quando tem o que dizer. Se tudo o que está na base entrou
no mesmo mês — o retrato de quem acabou de importar o cadastro —, a linha seria
um degrau afirmando "tudo apareceu de uma vez", o que é verdade sobre o dia da
importação e mentira sobre a história do negócio. Nesse caso o card mostra só o
número.

Conforme as datas forem sendo preenchidas, ou conforme entrarem cadastros
novos ao longo dos meses, a curva aparece sozinha.

A do MRR mostra o que foi **faturado** em cada fechamento, e precisa de pelo
menos dois para existir: mês sem fechamento não vira um ponto zero, porque zero
diria "faturamos nada" quando o que houve foi "ninguém fechou o mês".

> A publicação inclui uma atualização do banco (a data de cadastro de revendas e
> produtos). Nenhum dado existente é alterado.

## AlfaMatriz — 12/08/2026 — A tela de Sistemas mostra o resumo que já calculava

### Novidades

- **Faixa de resumo no topo de Sistemas**, com sistemas ativos, clientes
  ativos, MRR de atacado e preço médio por licença. Os quatro números já eram
  calculados a cada abertura da tela; faltava a tela desenhá-los.

### Correções

- **O preço médio por licença estava baixo demais.** Ele dividia a receita de
  atacado pelas licenças de **todos** os produtos, inclusive os desativados —
  que não geram receita nenhuma, porque o faturamento os ignora. Quanto mais
  produto aposentado no catálogo, menor o preço médio exibido, sem preço nenhum
  ter mudado. Agora o divisor conta só as licenças dos produtos ativos.

> "Por licença", e não "por cliente": um cliente com dois sistemas paga duas
> licenças. É o mesmo vocabulário do ranking de produtos no painel Comercial.

## AlfaMatriz — 12/08/2026 — O painel Comercial para de discordar de si mesmo

O Comercial mostrava, na mesma tela, dois números diferentes com o mesmo nome —
e listava produtos que o card logo acima dizia não existir mais.

### Correções

- **O total do ranking de produtos passa a se chamar "Licenças ativas".** Ele
  soma quantos clientes cada produto tem, então um cliente com dois sistemas
  entra duas vezes: nunca foi o número de clientes. Enquanto se chamava
  "Clientes ativos", a tela exibia 8 no card e 7 logo abaixo, sob o mesmo nome.
- **Produto desativado sai dos rankings e do MRR.** Ele continuava aparecendo
  na lista de produtos — sob um card que conta só os ativos — e ainda somava
  receita no "MRR de atacado", dinheiro que o fechamento nunca cobraria, porque
  o faturamento pula produto desativado.
- **Duas revendas com o mesmo nome voltam a ser duas linhas.** Em "Clientes por
  revenda" elas colapsavam numa só, somando a base das duas sob um rótulo que
  não dizia qual era qual.
- **O portfólio por categoria conta só os produtos ativos**, como o card acima
  dele.

### Novidades

- **O card "Clientes ativos" ganhou variação e minitendência**, iguais às do
  Centro de Controle — as duas telas agora desenham a mesma curva, da mesma
  origem.

> Os cards "Sistemas ativos", "Revendas ativas" e "MRR de atacado" seguem sem
> minitendência: o sistema ainda não guarda a data de entrada de revendas e
> sistemas, e uma curva tirada da data de importação mostraria um degrau falso.

## AlfaMatriz — 12/08/2026 — Os números das telas voltam a fechar

Os indicadores do Centro de Controle, do Faturamento e dos painéis mostravam
valores que não batiam entre si — e, em vários casos, não batiam nem com a
linha desenhada logo abaixo deles. Nenhuma regra de negócio mudou: o que muda é
que as contas passam a dar o mesmo resultado em toda tela que as mostra.

### Correções

- **A receita recorrente não zera mais na virada do mês.** Enquanto o
  fechamento da competência não era gerado não havia cobrança para somar, e o
  card mostrava R$ 0,00 — como se a receita tivesse evaporado no dia 1º. Agora
  ele mostra o valor **contratado**, o que o fechamento cobraria se rodasse
  agora, marcado como tal; assim que o fechamento roda, volta a ser o faturado.
- **A prévia do Faturamento passa a somar o mesmo que o botão "Gerar".** Ela
  não contava os módulos contratados, então prometia um total menor do que a
  cobrança que seria criada — numa tela cuja razão de existir é ser conferida
  antes de gerar. A conta escrita por extenso agora declara a parcela de
  módulos.
- **O MRR de atacado e o MRR dos produtos incluem os módulos.** Módulo é
  receita recorrente e entra na fatura; sem ele, os painéis anunciavam menos do
  que a casa fatura. Módulo de cliente já desativado deixou de ser somado.
- **O card de clientes parou de se contradizer.** Ele chegava a dizer "8
  clientes ativos" e, logo abaixo, "+10 no mês", porque a contagem do mês
  incluía cliente desativado que o total não conta.
- **Quem entrou é medido pela data de cadastro.** A base veio de importação, e
  o sistema usava a data em que o registro foi criado — o que fazia toda a base
  aparecer como entrada do mês e a curva de crescimento virar um degrau.
- **A minitendência do caixa parou de discordar do saldo.** Ajustes e
  transferências eram lidos ao contrário na curva histórica, e movimentação de
  conta encerrada era descontada de um saldo que não considera essas contas.
- **A folga de caixa deixou de encolher por causa de conta agendada.** A média
  de despesa incluía tudo que já estava lançado para os meses seguintes — então
  quanto mais organizada a agenda de contas, menor a folga que a tela mostrava.
- **A curva do "Atrasado" termina no valor impresso acima dela.** Ela vinha
  contando títulos que ainda nem tinham vencido.
- **Revenda desativada com receita no mês voltou à régua de origem.** O dinheiro
  dela entrava no total, mas a barra sumia — e a soma das barras deixava de
  bater com o número logo acima, sem nada explicando a diferença.

## AlfaMatriz — 12/08/2026 — Quadro agrupado, teclado, celular e ordem escolhida à mão

Última leva do redesenho da tela de Tarefas.

### Novidades

- **Raias.** O quadro pode ser agrupado por **responsável** ou por **sistema**,
  com o cabeçalho das etapas fixo no topo. Diferente do filtro, a raia não
  esconde nada: mostra tudo separado. É como se responde "quem está com o quê" e
  "onde cada produto está travado", que são perguntas que somem quando se olha
  coluna por coluna com todo mundo misturado. Na raia por pessoa, quem está com
  mais de duas tarefas andando ao mesmo tempo ganha um aviso.
- **O quadro no celular.** Uma etapa por vez, trocada por uma tira de botões com
  a contagem de cada uma. Antes eram cinco colunas espremidas numa tela onde
  cabe pouco mais de uma.
- **Atalhos de teclado.** Setas andam pelos cards e pelas colunas, `⇧` com as
  setas move a tarefa de etapa, `B` bloqueia, `M` abre o menu, `Enter` abre a
  tarefa, `C` cria rápido, `N` abre o formulário, `/` vai para a busca e `?`
  mostra a lista inteira. Nada dispara enquanto você está digitando.
- **Criação rápida.** No pé da coluna Aberta há um campo: escreva o título, dê
  Enter e a tarefa está aberta. Metade do que se abre no dia é uma frase, e para
  uma frase o formulário completo é uma cerimônia que faz a pessoa deixar para
  depois.
- **Ordem escolhida à mão.** Arrastando um card sobre outro da mesma coluna, a
  ordem passa a ser a que você escolheu. O quadro ordena sozinho por gravidade,
  mas "o que é mais grave" não é a mesma pergunta que "qual eu pego primeiro" —
  entre duas tarefas altas, quem conhece o trabalho sabe que uma destrava a
  outra. A coluna que ninguém arrumou continua ordenada sozinha.
- **Excluir tarefa**, diferente de cancelar. Cancelar encerra com motivo e fica
  no histórico; excluir apaga o registro, e serve para a tarefa que nunca
  deveria ter sido aberta. Fica no rodapé do detalhe, pede confirmação em dois
  passos e é só de quem faz triagem.

### Correções

- **Duas pessoas movendo o mesmo card não se atropelam mais.** Antes o segundo
  movimento vencia em silêncio, e quem moveu primeiro só descobria se
  recarregasse a tela. Agora o segundo é recusado, dizendo para onde a tarefa já
  tinha ido.
- **Arrastar um card não abre mais a tarefa no meio do gesto.** O card faz as
  duas coisas — abre no clique e arrasta —, e o começo de qualquer arrasto
  contava como clique.

> A publicação inclui uma atualização do banco (a posição do card na coluna).
> Nenhuma tarefa muda de lugar.

## AlfaMatriz — 12/08/2026 — Atualizações deixam de ser sentidas por quem está usando

Até aqui, publicar uma versão nova mexia no sistema **enquanto ele atendia**.
Por cerca de dois minutos, quem estivesse trabalhando podia encontrar telas com
erro, botões que não respondiam ou uma página em branco — e, se a atualização
falhasse no meio, o sistema ficava quebrado até alguém arrumar à mão. Era o
motivo de as publicações ficarem para o fim do dia.

Agora a versão nova é montada por completo **ao lado** da que está no ar, testada
ali, e só entra quando está pronta e respondendo. A troca é instantânea. É o
mesmo mecanismo que o AlfaControl já usa há tempos.

### Melhorias

- **Publicar não interrompe mais ninguém.** A versão nova é preparada numa área
  separada e conferida antes de entrar. Quem estiver com uma tela aberta no
  momento da troca continua de onde parou.
- **Atualização que dá errado não chega a aparecer.** Falhando qualquer etapa do
  preparo, o sistema simplesmente continua na versão anterior — sem nenhuma
  alteração e sem ninguém perceber que houve tentativa.
- **Versão com problema volta sozinha.** Se a versão nova entrar e o sistema não
  responder, a anterior volta ao ar em cerca de um segundo, sem esperar por
  ninguém. Antes, um problema fora do horário comercial ficaria de pé até
  alguém acordar.
- **Voltar de versão passou a ser imediato.** A versão anterior fica inteira e
  pronta no servidor. Voltar deixou de significar reconstruir tudo — de ~2
  minutos para ~1 segundo.
- **O ambiente de teste passou a usar o mesmo caminho da produção.** Além de
  ensaiar o mecanismo antes de ele valer para o faturamento, o ambiente de teste
  deixou de ficar servindo código ainda não verificado enquanto a verificação
  rodava.
- **Anexos de cobranças e contas a pagar saíram de dentro da versão.** Eles
  passam a viver num lugar próprio no servidor: uma troca de versão não tem mais
  como fazer arquivo anexado sumir da vista.

> Nenhuma ação é necessária da sua parte. A mudança é no servidor; as telas e os
> dados são exatamente os mesmos.

## AlfaMatriz — 11/08/2026 — Entrar no quadro deixou de exigir acesso de administrador

Até aqui, quem trabalhava no quadro de Tarefas precisava do mesmo acesso de quem
organiza o trabalho de todo mundo. Não havia meio-termo: ou a pessoa entrava
como administradora, ou não entrava.

Agora existe o perfil **Membro do time**, e a diferença é sobre **o que a pessoa
decide**, não sobre cargo. Quem é membro trabalha no quadro igual: abre tarefa,
comenta, marca checklist, bloqueia o que travou e move as próprias tarefas. O
que ele não faz é priorizar, escolher quem faz e mexer no que está com outra
pessoa.

### Novidades

- **Perfil "Membro do time".** Para dar acesso a alguém, é só atribuir esse
  perfil em vez do de administrador.
- **Tarefa aberta por um membro entra como "A definir" e sem responsável.** Os
  dois campos nem aparecem no formulário dele, com uma linha explicando que essa
  decisão é da triagem. É a razão de a prioridade "A definir" existir: sem ela,
  a tarefa cairia em "Média" por omissão e o padrão viraria uma classificação
  que ninguém fez.
- **O quadro não oferece o que vai recusar.** Um card que está com outra pessoa
  não arrasta e não mostra o botão de mover — e, passando o mouse, ele diz o
  porquê: *"Esta tarefa está com Camila Reis. Só quem faz triagem move o
  trabalho de outra pessoa."*

### Correções

- **Entrar com um perfil restrito levava a uma tela de acesso negado.** O
  sistema mandava todo mundo para o Centro de Controle depois do login, o que
  funcionava enquanto todo perfil o enxergava. Quem só tem o quadro de tarefas
  batia num 403 logo depois de digitar a senha certa — o que parece conta
  quebrada, e não tela que não é sua. Agora o login leva à primeira tela que a
  conta realmente abre. Para quem tem o Centro de Controle, nada muda.

> A publicação não exige nada da sua parte: o perfil novo é criado sozinho, e
> nenhuma conta existente muda de acesso.

## AlfaMatriz — 11/08/2026 — Checklist na tarefa, limite por coluna e triagem visível

Quatro mudanças no quadro de Tarefas, seguindo o novo desenho da tela.

### Novidades

- **Checklist dentro da tarefa.** Abrindo a tarefa, agora há uma lista de
  conferência: itens que se marcam, com barra de progresso, texto editável no
  lugar, reordenação arrastando e remoção. O card mostra o progresso ("✓ 2/4"),
  então dá para ver de fora quanto ainda falta.
  É lista de conferência, não subtarefa: o item não tem responsável nem etapa e
  não aparece no quadro. Trabalho que precisa de dono próprio continua sendo uma
  tarefa à parte.
- **Prioridade "A definir".** Quem abre uma tarefa nem sempre é quem decide a
  urgência dela — e, sem essa opção, o cadastro caía em "Média" por omissão,
  fazendo o padrão virar uma classificação que ninguém fez. As tarefas assim
  ficam no fim da coluna e o cabeçalho conta quantas estão **aguardando
  triagem**.
- **Limite de tarefas por coluna.** "Em andamento" e "Em testes" passam a
  mostrar "2/3", e o contador fica âmbar com o aviso "acima do limite" quando
  passa de três. Tarefa travada não ocupa vaga: o limite existe para conter o
  que está sendo tocado ao mesmo tempo, e quem está esperando terceiro não está
  produzindo.

### Melhorias

- **O aviso de tarefa esquecida passou a valer em todas as colunas**, com prazo
  próprio para cada uma: 24h em Aberta e em Em testes, 48h em Ajustes e 72h em
  Em andamento. Antes só Aberta e Em testes acendiam, com o mesmo prazo — e a
  tarefa que mais apodrece, a que está há dias em andamento, não era vigiada por
  ninguém. O Backlog continua sem prazo, porque ali esperar é o esperado.
- **O card ficou mais legível.** O responsável virou um círculo com as iniciais
  (o nome completo aparece ao passar o mouse) e o botão "Mover" virou uma seta.
  Os dois nomes — o da pessoa e o do sistema — disputavam a mesma linha e saíam
  cortados. Tarefa sem responsável continua dizendo isso com todas as letras, ao
  lado de um círculo tracejado.

> A publicação inclui uma atualização do banco: a tabela do checklist e a nova
> opção de prioridade. Nenhuma tarefa existente muda de lugar ou de prioridade.

## AlfaMatriz — 11/08/2026 — A tarefa travada não muda mais de lugar

A coluna "Bloqueada", criada hoje mais cedo, saiu do quadro. No lugar dela, a
tarefa travada **fica na coluna em que está** e ganha uma tarja âmbar com o
motivo, o tempo parado e um botão de destravar.

O problema da coluna era que ela apagava a informação mais útil: com o card
dentro dela, ninguém sabia se aquele trabalho tinha parado no meio do
desenvolvimento ou já em teste — e o sistema tinha que adivinhar para onde
devolver a tarefa quando ela destravasse. Agora não há o que adivinhar.

### Novidades

- **Tarja de bloqueio no card.** O motivo aparece embaixo do título, em duas
  linhas, junto do tempo travado ("Bloqueada há 2d"). Antes era preciso abrir a
  tarefa para descobrir o que estava esperando.
- **Faixa "Bloquear" no fim do quadro**, ao lado da faixa "Concluir". Arraste o
  card até ela e escreva o que trava. A faixa também mostra quantas tarefas
  estão travadas.
- **Painel de motivo com nome e explicação.** Quando o movimento pede um texto
  — bloquear, cancelar, devolver para ajustes, concluir —, abre um painel que
  diz o que vai acontecer ("Bloqueando a tarefa"), explica numa linha por que o
  texto está sendo pedido, e cujo botão nomeia o resultado ("Bloquear tarefa")
  em vez de dizer "Confirmar", que é o que se aperta sem ler. A coluna de
  destino fica destacada enquanto você escreve.

### Melhorias

- **Mover uma tarefa travada a destrava.** O bloqueio é sempre sobre o trabalho
  de uma etapa — "esperando o cliente validar" é uma frase sobre a fase de
  testes. Ao mudar de etapa, a marca sai, porque alguém agiu.
- **A tarefa travada continua contando o tempo da etapa em que está**, sem
  ganhar uma passagem extra no histórico só por ter sido bloqueada.

> A publicação inclui uma atualização do banco. As tarefas que estiverem na
> coluna Bloqueada voltam sozinhas para a etapa de onde saíram, mantendo o
> motivo e o tempo travado.

## AlfaMatriz — 11/08/2026 — O quadro passou a caber o trabalho que não é desenvolvimento

Até aqui, o quadro de Tarefas só sabia acompanhar um tipo de trabalho: o ciclo
de desenvolvimento. Toda tarefa tinha de passar por "Em desenvolvimento" e por
"Em testes", e só fechava com um relatório de teste aprovado. Uma tarefa como
**"entrar em contato com o fabricante do equipamento"** não tem nada disso — e
para poder ser concluída, ela precisava fingir que foi desenvolvida e testada.

Agora a tarefa tem **tipo**, e é o tipo que decide o caminho dela. Junto veio a
etapa **Bloqueada**, para a tarefa que travou esperando alguém, e a liberdade de
devolver um card para a etapa anterior sem cerimônia.

### Novidades

- **Tipo de tarefa: Desenvolvimento ou Operacional.** A de desenvolvimento segue
  o ciclo inteiro e continua só fechando com teste aprovado. A operacional —
  falar com fornecedor, renovar certificado, resolver algo de infraestrutura —
  vai de "Em andamento" direto para "Concluída", sem passar por testes e sem
  relatório. As duas dividem o mesmo quadro; o filtro de tipo isola uma delas
  quando você quiser ver só o ciclo de desenvolvimento.
- **Coluna "Bloqueada", para o trabalho que travou.** Quando a tarefa para por
  causa de alguém de fora — o cliente não responde, falta acesso, o fornecedor
  não retorna —, ela sai de "Em andamento" e vai para Bloqueada, dizendo o que
  está travando. Antes não havia para onde levar esse card: ele ficava parado
  numa coluna que dizia que alguém estava trabalhando nele. E como cada etapa é
  cronometrada, o tempo que se perde esperando os outros passou a ser um número
  que dá para ver.
- **Reabrir tarefa cancelada.** Cancelar é um clique, e cancelar por engano
  custava caro: a única saída era recadastrar a tarefa do zero, perdendo a
  conversa e todo o histórico dela. Agora a cancelada volta pelo histórico, para
  a fila de Aberta e sem responsável — porque retomar o que foi cancelado
  costuma ser uma decisão nova, e muitas vezes de outra pessoa.

### Melhorias

- **O quadro mostra para onde o card pode ir, enquanto você arrasta.** Ao pegar
  um card, as colunas que não aceitam aquela tarefa ficam apagadas. Antes o
  quadro deixava você arrastar para qualquer lugar e só respondia depois, com um
  aviso de "transição inválida" — o caminho parecia existir até o fim. Isso vale
  especialmente para a tarefa operacional, que não tem como ir para "Em testes".
- **Arrastar para uma coluna que pede explicação abre a explicação.** Bloquear,
  cancelar e devolver para ajustes precisam de um texto, e no meio de um arrasto
  não há onde escrever. Antes, soltar o card nessas colunas simplesmente não
  fazia nada — nem movia, nem avisava, o que parecia defeito. Agora o arrasto
  abre a caixinha do card já com o destino escolhido, e é só escrever e
  confirmar.
- **Uma faixa "Concluir ✓" no fim do quadro.** Como Concluída não tem coluna,
  encerrar uma tarefa só era possível pelo menu do card — a ação mais importante
  do fluxo era a única sem gesto. Agora dá para arrastar o card até a faixa, que
  abre a confirmação: pedindo o relatório de teste, se for tarefa de
  desenvolvimento, ou só confirmando, se for operacional.
- **Escolher o responsável já move a tarefa.** Direcionar uma tarefa da coluna
  Aberta a leva para o Backlog no mesmo salvar, e tirar o responsável de uma
  tarefa do Backlog a devolve para Aberta. Antes isso só valia na criação: na
  edição era preciso escolher a pessoa e depois arrastar o card à mão.
- **Devolver um card ficou simples.** De "Em andamento" dá para voltar ao
  Backlog, e de "Em testes" dá para voltar a "Em andamento" sem precisar
  declarar uma reprovação que não houve. Isso não é só conforto: como toda volta
  precisava virar "Ajustes necessários", aquela coluna acabava contando erro de
  clique junto com defeito de verdade, e deixava de servir para medir
  retrabalho.
- **"Em desenvolvimento" agora se chama "Em andamento".** A coluna passou a
  receber também tarefa operacional, e um telefonema parado numa coluna chamada
  "Em desenvolvimento" faria a coluna dizer o que não é. As tarefas e o
  histórico não mudaram de lugar — mudou só o nome na tela.

### Correções

- **Reabrir uma tarefa concluída não vem mais com o teste antigo aprovado.** Uma
  tarefa que já tinha sido concluída, quando reaberta e mexida, podia ser
  concluída de novo **sem nenhum teste novo**: o sistema aceitava o relatório
  aprovado do ciclo anterior como prova. Ou seja, o teste que provava o código
  de antes valia como prova do código de depois. Agora cada passagem por "Em
  testes" pede o seu próprio relatório — o que vale também para a tarefa que
  voltou de "Ajustes necessários".

> A publicação inclui uma atualização do banco. As tarefas que já existem
> continuam exatamente onde estão, e todas elas entram como tipo
> **Desenvolvimento**.

## AlfaMatriz — 11/08/2026 — Busca e conversa nas tarefas, telas mais rápidas

### Novidades

- **Busca e filtros no quadro de tarefas**: achar uma tarefa dependia de percorrer coluna por coluna, ou página por página no histórico. Agora dá para buscar por texto — título, resumo, detalhes e também o que foi escrito nos comentários — e filtrar por sistema, responsável, prioridade e desfecho. O mesmo formulário serve o quadro e o histórico, e o recorte fica no endereço da página: dá para guardar nos favoritos ou mandar o link pronto para alguém.
- **Comentários na tarefa**: o que não cabia no título nem no resumo passa a ter lugar. Dá para escrever, corrigir e remover. Corrigir mantém a data original e o lugar da frase na conversa — até agora a única saída para um comentário errado era apagar e reescrever, perdendo as duas coisas.

### Melhorias

- **Listagens abrem mais rápido**: Revendas, Sistemas, Produtos, Despesas fixas e Histórico de tarefas carregavam a base inteira numa resposta só. Agora vêm de 20 em 20. Os totais e indicadores continuam somando a lista completa, não a página — o número no rodapé não muda ao virar de página.
- **Nova identidade nos ícones**: o símbolo da Matriz passa a valer no ícone do navegador e no atalho instalado no celular, com o desenho preenchido, mais legível em tamanho pequeno.
- **O aviso não empurra mais a tela**: quando uma confirmação aparecia, a página inteira descia um degrau e voltava ao sumir — quem estava lendo perdia a linha e quem estava mirando um botão acabava clicando no de baixo.

### Correções

- **Login em aba parada dava erro sem saída.** A tela de login costuma ficar aberta horas numa aba de fundo; ao clicar em "Entrar", o sistema respondia com uma página de erro sem nenhum caminho de volta, e só abrindo outra aba dava para entrar.
- **O estado do cliente era gravado diferente do que a tela mostrava.** No cadastro, a UF aparecia em maiúscula no campo — "ES" — e chegava ao banco em minúscula. A tela concordava com a intenção e discordava do que ficava guardado.
- **Cadastrar uma despesa fixa lançava o mês inteiro junto.** Salvar uma despesa gerava as parcelas de todas as despesas vigentes, e não apenas a que estava sendo cadastrada.
- **Empresa duplicada ao integrar com outro sistema.** Quando o CNPJ estava cadastrado com máscara — `52.638.029/0001-05` — a comparação com o outro sistema nunca reconhecia o mesmo documento, e o registro entrava de novo. Era a duplicação que a integração existe justamente para evitar, com risco de cobrar a mesma empresa duas vezes.
- **Clique duplo criava registro em dobro.** Em "Nova tarefa" nascia um segundo card no quadro, e no "Salvar" do comentário a mesma frase era publicada duas vezes.
- **A tela de tarefa pedia dois envios para uma só passada.**
- **Menu da tabela abria sem borda no tema claro**, colado no conteúdo e sem recorte visível.
- **O botão "Mover" ficava fora da borda do card** no quadro de tarefas.

## AlfaMatriz — 11/08/2026 — Publicação de novas versões destravada

Uma publicação pedida no meio da tarde não chegou ao sistema, e a apuração mostrou que nada vinha chegando havia 1h20 — enquanto o painel de acompanhamento mostrava tudo normal. As correções abaixo restabelecem a publicação e tiram do escuro as três formas de falha que a mantinham invisível. **Nenhum dado foi perdido e o sistema esteve no ar o tempo todo**: o que ficou parado foi a chegada das versões novas.

### Correções

- **As atualizações pararam de chegar por 1h20, sem nenhum aviso.** Uma marcação de versão antiga foi reaproveitada apontando para outro ponto do histórico. A partir daí, o programa que leva as versões novas ao servidor passou a desistir logo no primeiro passo — e desistia antes de olhar qualquer versão, inclusive a nova, que não tinha relação nenhuma com a marcação alterada. Sem a correção, a próxima notícia seria "publiquei ontem e não está no ar".
- **O painel dizia que estava tudo certo com a publicação parada.** O indicador mostrava o resultado da última publicação bem-sucedida, e não a tentativa em curso. Sistema parado aparecendo como saudável é pior que sistema parado: agora a falha é sinalizada, e o motivo fica registrado em vez de descartado.
- **Recursos novos podiam nascer invisíveis.** A publicação não aplicava as permissões da versão nova, então o ambiente de produção e o de teste chegaram a rodar o mesmo código com funcionalidades diferentes — telas somem do menu e respondem "sem acesso", sem erro nenhum que denuncie a causa.
- **O botão "Publicar" do painel não fazia nada.** Para o AlfaMatriz, o clique caía num "sistema desconhecido" e nada acontecia. Passou despercebido porque o sistema se atualiza sozinho de 5 em 5 minutos: ele andava, só não obedecia a quem mandava.

### Melhorias

- **Duas publicações ao mesmo tempo não se atropelam mais.** Com o botão do painel voltando a funcionar, o clique e a atualização automática podiam cair na mesma janela e trabalhar sobre os mesmos arquivos. Agora a segunda espera a primeira terminar. Aconteceu na prática três minutos depois da correção, e foi tratado como devia.
- **A verificação automática de saúde passou a incluir o AlfaMatriz.** De 5 em 5 minutos o sistema é consultado junto com os demais — até então ele estava fora dessa lista, e uma indisponibilidade só apareceria quando alguém percebesse.
- **O ambiente de teste passou a rodar as tarefas automáticas**, como o fechamento mensal de competência e o retrato dos sistemas integrados. Elas nunca haviam rodado lá: qualquer defeito nesse tipo de rotina estreava direto em produção. O ambiente de teste também ganhou a cópia diária do banco.
- **O acompanhamento do painel deixou de acusar alteração indevida onde não havia** — um alerta fixo e falso que treinava a ignorar justamente o indicador que denuncia servidor rodando versão velha.

> Nenhuma ação é necessária da sua parte. Tudo o que está descrito aqui já está no ar, com exceção do último item, que entra na próxima publicação.
