/**
 * O que o tutorial mostra, na ordem (T-715). Quem conduz é o `tutorial.js`.
 *
 * `alvo`: o que fica destacado; com `juntos`, tudo o que o seletor achar. Alvo fora
 * da tela (permissão, celular, coluna vazia) pula o passo.
 * `clique`: o passo termina clicando no destaque. `limpo`: fecha antes o que os
 * passos anteriores abriram. `antes`: prepara a tela.
 */
export const naTela = (el) => {
    const r = el.getBoundingClientRect();

    return r.width > 0 && r.height > 0 && getComputedStyle(el).visibility !== 'hidden';
};
export const achar = (seletor) => [...document.querySelectorAll(seletor)].find(naTela);

const doForm = (...nomes) => nomes.map((n) => `[data-modal="nova-tarefa"] div:has(> [name="${n}"])`).join();

const chat = () => window.Alpine.$data(document.querySelector('[data-chat]'));

/**
 * Uma conversa inventada. Abrir uma de verdade marcaria as mensagens como lidas, e
 * quem ainda não tem conversa não veria nada.
 */
function conversaDeExemplo() {
    const ha = (minutos) => new Date(Date.now() - minutos * 60000).toISOString();
    const mensagem = (id, minutos, autor, corpo, mais = {}) => ({ id, quando: ha(minutos), autor, corpo, minha: autor === 'Você', ...mais });
    const titulo = 'Relatório por turma';

    Object.assign(chat(), {
        total: 1,
        conversas: [{ tarefa_id: 1, titulo, previa: 'Ana: O cliente quer em PDF.', novas: 1 }],
        exemplo: {
            tarefa: { id: 1, titulo, espera_de: 'Bruno Exemplo', rodadas: 1 },
            presenca: [{ online: true }],
            participantes: ['Ana Exemplo', 'Bruno Exemplo', 'Você'],
            adicionaveis: [{ id: 3, nome: 'Carla Exemplo' }],
            pessoas: [{ id: 1, nome: 'Ana Exemplo' }, { id: 2, nome: 'Bruno Exemplo' }],
            pode_perguntar: true,
            mensagens: [
                mensagem(1, 50, 'Você', 'Vou começar hoje.', { tique: 'lida' }),
                mensagem(2, 30, 'Ana Exemplo', 'O cliente quer em PDF.', { nova: true }),
                mensagem(3, 5, 'Você', '@Bruno Exemplo entra a turma da noite?', { pergunta: true, tique: 'entregue' }),
            ],
        },
    });
}

/** Digita o "@" no campo, para a lista de nomes abrir. */
function perguntar() {
    const campo = document.querySelector('[data-chat] textarea');
    campo.value = '@';
    campo.dispatchEvent(new Event('input', { bubbles: true }));
}

export function fecharChat() {
    if (chat().aberto) chat().alternar();
    if (! chat().exemplo) return;
    Object.assign(chat(), { exemplo: null, conversas: [], total: 0, texto: '', citando: null, adicionando: false });
    chat().bater();
}

export const PASSOS = [
    { alvo: '[data-barra-de-filtros] label:has([type="search"]), [data-barra-de-filtros] [data-folha-botao]', juntos: true, limpo: true, titulo: 'Busca e filtros', texto: 'Os filtros agora ficam guardados neste botão, para sobrar espaço para as tarefas.' },
    { alvo: '[data-cards] > [data-tarefa]', titulo: 'Cartão da tarefa', texto: 'Mostra quem faz, há quanto tempo está parada e os prazos do time e do cliente. Arraste para mudar de etapa.' },

    { alvo: '[data-nova-tarefa]', clique: true, titulo: 'Nova tarefa', texto: 'O formulário mudou. Veja como ficou.' },
    { alvo: doForm('titulo', 'resumo', 'tipo', 'sistema_id'), juntos: true, titulo: 'O que precisa ser feito', texto: 'Enquanto você escreve, aparecem tarefas parecidas, para não abrir a mesma duas vezes.' },
    { alvo: '[data-combinado]', titulo: 'Quem pediu e para quando', texto: 'Novo e obrigatório: quem pediu e o prazo combinado com o cliente. Se não há prazo, marque “Sem prazo combinado”.' },

    { alvo: '[data-cards] > [data-tarefa]', clique: true, limpo: true, titulo: 'Tarefa aberta', texto: 'A tela da tarefa também é nova.' },
    { alvo: '[data-detalhe] [title="Clique para editar"]', juntos: true, titulo: 'Clique para mudar', texto: 'Não há mais Editar nem Salvar: clique no texto, mude e pronto.' },
    { alvo: '[data-detalhe] [data-pedaco^="passo-"] > *', titulo: 'Próximo passo', texto: 'Diz o que falta para a tarefa andar.' },
    { alvo: '[data-detalhe] aside .grid:has([name])', juntos: true, titulo: 'Dados da tarefa', texto: 'Responsável, prioridade, prazos e quem pediu. Também mudam com um clique.' },
    { alvo: '[data-detalhe] [aria-label="Mais ações"]', titulo: 'Mais ações', texto: 'Bloquear, arquivar e excluir ficam aqui.' },

    { alvo: '[data-chat] > button', clique: true, limpo: true, antes: conversaDeExemplo, titulo: 'Conversas', texto: 'Cada tarefa tem a sua conversa. Elas ficam neste canto, em qualquer tela.' },
    { alvo: '[data-chat] [data-conversa]', clique: true, titulo: 'Abrir a conversa', texto: 'Esta é um exemplo.' },
    { alvo: '[data-chat] [x-ref="mensagens"]', titulo: 'Mensagens', texto: '✓ é enviada, ✓✓ é entregue e ✓✓ colorido é lida.' },
    { alvo: '[data-chat] [title="Ver quem está na conversa"] + button', titulo: 'Adicionar pessoas', texto: 'Chame mais alguém para a conversa.' },
    { alvo: '[data-chat] [role="option"]', clique: true, antes: perguntar, titulo: 'Perguntar a alguém', texto: 'Precisa de uma resposta? Digite @ e escolha a pessoa.' },
    { alvo: '[data-chat] form', titulo: 'A tarefa fica aguardando', texto: 'Ao enviar, a pessoa é avisada, e o quadro mostra que a tarefa espera a resposta dela.' },
];
