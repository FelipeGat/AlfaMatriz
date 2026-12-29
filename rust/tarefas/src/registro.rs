//! Gravar como o Laravel grava: só o que mudou, com a hora de São Paulo, e cada mudança
//! deixando a sua linha na auditoria (`app/Concerns/Auditavel.php`).

use chrono::{NaiveDate, NaiveDateTime, Timelike, Utc};
use chrono_tz::America::Sao_Paulo;
use serde_json::{Map, Value, json};
use sqlx::{MySql, MySqlConnection, QueryBuilder, Row};

use crate::dominio::Id;
use crate::sessao::Quem;

#[derive(Debug, Clone, PartialEq)]
pub enum Valor {
    Nulo,
    Int(i64),
    Texto(String),
    Hora(NaiveDateTime),
    Dia(NaiveDate),
    Bool(bool),
    /// Vai para o banco e nunca para a auditoria.
    Segredo(String),
}

impl From<Id> for Valor {
    fn from(v: Id) -> Self {
        Valor::Int(v as i64)
    }
}
impl From<i64> for Valor {
    fn from(v: i64) -> Self {
        Valor::Int(v)
    }
}
impl From<u32> for Valor {
    fn from(v: u32) -> Self {
        Valor::Int(v.into())
    }
}
impl From<&str> for Valor {
    fn from(v: &str) -> Self {
        Valor::Texto(v.to_owned())
    }
}
impl From<String> for Valor {
    fn from(v: String) -> Self {
        Valor::Texto(v)
    }
}
impl From<NaiveDateTime> for Valor {
    fn from(v: NaiveDateTime) -> Self {
        Valor::Hora(v)
    }
}
impl From<NaiveDate> for Valor {
    fn from(v: NaiveDate) -> Self {
        Valor::Dia(v)
    }
}
impl From<bool> for Valor {
    fn from(v: bool) -> Self {
        Valor::Bool(v)
    }
}
impl<T: Into<Valor>> From<Option<T>> for Valor {
    fn from(v: Option<T>) -> Self {
        v.map_or(Valor::Nulo, Into::into)
    }
}

impl Valor {
    /// Como o banco o devolveria em texto.
    fn no_banco(&self) -> Option<String> {
        Some(match self {
            Valor::Nulo => return None,
            Valor::Int(n) => n.to_string(),
            Valor::Texto(t) | Valor::Segredo(t) => t.clone(),
            Valor::Hora(h) => h.format("%Y-%m-%d %H:%M:%S").to_string(),
            Valor::Dia(d) => d.to_string(),
            Valor::Bool(b) => u8::from(*b).to_string(),
        })
    }

    fn na_auditoria(&self) -> Value {
        match self {
            Valor::Int(n) => json!(n),
            Valor::Bool(b) => json!(b),
            Valor::Dia(d) => json!(format!("{d} 00:00:00")),
            Valor::Segredo(_) => json!("(oculto)"),
            outro => json!(outro.no_banco()),
        }
    }

    fn ligar(self, q: &mut QueryBuilder<MySql>) {
        match self {
            Valor::Nulo => q.push("NULL"),
            Valor::Int(n) => q.push_bind(n),
            Valor::Texto(t) | Valor::Segredo(t) => q.push_bind(t),
            Valor::Hora(h) => q.push_bind(h),
            Valor::Dia(d) => q.push_bind(d),
            Valor::Bool(b) => q.push_bind(b),
        };
    }
}

pub type Campos = Vec<(&'static str, Valor)>;

/// Uma tabela auditada. `inteiros` são as colunas que saem como número na auditoria.
pub struct Modelo {
    pub tabela: &'static str,
    classe: &'static str,
    recurso: &'static str,
    /// O que dá nome ao registro na auditoria: uma coluna, ou uma conta em SQL com as da linha.
    nome: &'static str,
    corta_o_nome: bool,
    inteiros: &'static [&'static str],
    /// As demais, para a exclusão guardar a linha inteira.
    textos: &'static [&'static str],
}

pub const TAREFA: Modelo = Modelo {
    tabela: "tarefas",
    classe: "App\\Models\\Tarefa",
    recurso: "tarefas",
    nome: "titulo",
    corta_o_nome: false,
    inteiros: &[
        "sistema_id", "tarefa_pai_id", "duplicada_de_id", "responsavel_id", "criado_por_id", "arquivada_por_id",
        "rodadas", "interlocutor_id", "pergunta_de_id", "pergunta_para_id",
    ],
    textos: &[
        "titulo", "resumo", "detalhes", "defeito_quem", "defeito_quando", "tipo", "prioridade", "status",
        "bloqueado_em", "bloqueio_motivo", "arquivada_em", "arquivamento_motivo", "arquivamento_nota", "retorno_de",
        "retorno_motivo", "retorno_anexo_ids", "pergunta_em", "iniciada_em", "prazo", "pedido_por", "combinado_para",
        "versao_producao",
    ],
};

pub const COMENTARIO: Modelo = Modelo {
    tabela: "tarefa_comentarios",
    classe: "App\\Models\\TarefaComentario",
    recurso: "tarefas",
    nome: "corpo",
    corta_o_nome: true,
    inteiros: &["tarefa_id", "autor_id", "pergunta"],
    textos: &["corpo", "editado_em"],
};

pub const ITEM: Modelo = Modelo {
    tabela: "tarefa_itens",
    classe: "App\\Models\\TarefaItem",
    recurso: "tarefas",
    nome: "texto",
    corta_o_nome: false,
    inteiros: &["tarefa_id", "feito"],
    textos: &["texto"],
};

pub const ANEXO: Modelo = Modelo {
    tabela: "tarefa_anexos",
    classe: "App\\Models\\TarefaAnexo",
    recurso: "tarefas",
    nome: "nome_original",
    corta_o_nome: false,
    inteiros: &["tarefa_id", "autor_id", "tamanho"],
    textos: &["nome_original", "nome_arquivo", "mime", "caminho", "caminho_miniatura"],
};

pub const PESSOA: Modelo = Modelo {
    tabela: "users",
    classe: "App\\Models\\User",
    recurso: "usuarios",
    nome: "name",
    corta_o_nome: false,
    inteiros: &["aviso_sonoro", "revenda_id", "ativo", "primeiro_acesso"],
    textos: &["name", "email", "espera_silenciada_ate"],
};

/// Calar um erro é decisão de alguém: quando ele fizer falta, a pergunta é quem calou e quando.
pub const IGNORADO: Modelo = Modelo {
    tabela: "vigia_ignorados",
    classe: "App\\Models\\VigiaIgnorado",
    recurso: "manutencao",
    nome: "CONCAT('Vigia ignora «', padrao, '»', COALESCE(
             (SELECT CONCAT(' no ', s.nome) FROM sistemas s WHERE s.id = vigia_ignorados.sistema_id), ' em todos os sistemas'))",
    corta_o_nome: false,
    inteiros: &["sistema_id"],
    textos: &["padrao"],
};

pub const LEAD: Modelo = Modelo {
    tabela: "leads",
    classe: "App\\Models\\Lead",
    recurso: "leads",
    nome: "nome",
    corta_o_nome: false,
    inteiros: &["revenda_id", "sistema_id", "vendedor_id", "cliente_id"],
    textos: &[
        "nome", "cpf_cnpj", "email", "telefone", "tipo_interesse", "origem", "estagio", "estagio_atualizado_em",
        "valor_estimado", "motivo_perda", "observacoes", "proximo_passo",
    ],
};

pub const LEAD_COMENTARIO: Modelo = Modelo {
    tabela: "lead_comentarios",
    classe: "App\\Models\\LeadComentario",
    recurso: "leads",
    nome: "CONCAT('comentário em ', (SELECT l.nome FROM leads l WHERE l.id = lead_comentarios.lead_id))",
    corta_o_nome: false,
    inteiros: &["lead_id", "autor_id"],
    textos: &["texto"],
};

pub const LEAD_ANEXO: Modelo = Modelo {
    tabela: "lead_anexos",
    classe: "App\\Models\\LeadAnexo",
    recurso: "leads",
    nome: "nome_original",
    corta_o_nome: false,
    inteiros: &["lead_id", "autor_id", "tamanho"],
    textos: &["nome_original", "nome_arquivo", "mime", "caminho"],
};

pub const CLIENTE: Modelo = Modelo {
    tabela: "clientes",
    classe: "App\\Models\\Cliente",
    recurso: "clientes",
    nome: "nome",
    corta_o_nome: false,
    inteiros: &["revenda_id", "gestor_cliente_id", "nota_fiscal", "ativo", "dia_vencimento"],
    textos: &[
        "nome", "nome_fantasia", "razao_social", "cpf_cnpj", "tipo_pessoa", "cep", "logradouro", "numero", "bairro",
        "cidade", "uf", "complemento", "latitude", "longitude", "inscricao_estadual", "inscricao_municipal",
        "tipo_cliente", "valor_mensal", "forma_pagamento_recebimento", "data_cadastro", "observacoes",
    ],
};

pub const REVENDA: Modelo = Modelo {
    tabela: "revendas",
    classe: "App\\Models\\Revenda",
    recurso: "revendas",
    nome: "nome",
    corta_o_nome: false,
    inteiros: &["ativo", "cobranca_por_cliente", "dia_vencimento", "conta_financeira_id"],
    textos: &[
        "nome", "cnpj", "contato_nome", "contato_email", "contato_telefone", "data_cadastro", "email_financeiro", "cep",
        "logradouro", "numero", "bairro", "cidade", "uf",
    ],
};

/// O catálogo. A chave de integração e os códigos do vigia e do monitor não entram na auditoria.
pub const SISTEMA: Modelo = Modelo {
    tabela: "sistemas",
    classe: "App\\Models\\Sistema",
    recurso: "sistemas",
    nome: "nome",
    corta_o_nome: false,
    inteiros: &["ativo"],
    textos: &[
        "nome", "slug", "natureza", "categoria", "unidade_cobranca", "base_url", "url_acesso", "capacidades", "versao", "responsavel",
        "data_cadastro",
    ],
};

pub const PRECO: Modelo = Modelo {
    tabela: "precos_atacado",
    classe: "App\\Models\\PrecoAtacado",
    recurso: "sistemas",
    nome: "nome",
    corta_o_nome: false,
    inteiros: &["sistema_id", "revenda_id", "unidades_inclusas", "limite_unidades", "ordem"],
    textos: &["nome", "preco_base", "valor_excedente_unidade", "vigencia_inicio", "vigencia_fim"],
};

pub const COBRANCA: Modelo = Modelo {
    tabela: "cobrancas",
    classe: "App\\Models\\Cobranca",
    recurso: "cobrancas",
    nome: "descricao",
    corta_o_nome: false,
    inteiros: &["revenda_id", "cliente_id", "sistema_id", "conta_financeira_id"],
    textos: &[
        "descricao", "valor", "data_vencimento", "data_pagamento", "valor_pago", "status", "tipo", "competencia", "forma_pagamento", "detalhamento",
    ],
};

pub const COBRANCA_ANEXO: Modelo = Modelo {
    tabela: "cobranca_anexos",
    classe: "App\\Models\\CobrancaAnexo",
    recurso: "cobrancas",
    nome: "nome_original",
    corta_o_nome: false,
    inteiros: &["cobranca_id", "tamanho"],
    textos: &["tipo", "nome_original", "nome_arquivo", "caminho"],
};

pub const DESPESA: Modelo = Modelo {
    tabela: "contas_pagar",
    classe: "App\\Models\\ContaPagar",
    recurso: "contas_pagar",
    nome: "descricao",
    corta_o_nome: false,
    inteiros: &["conta_fixa_pagar_id", "centro_custo_id", "conta_id", "fornecedor_id", "conta_financeira_id"],
    textos: &["descricao", "valor", "data_vencimento", "data_pagamento", "valor_pago", "status", "tipo", "competencia", "forma_pagamento"],
};

/// A despesa que se repete todo mês.
pub const RECORRENTE: Modelo = Modelo {
    tabela: "contas_fixas_pagar",
    classe: "App\\Models\\ContaFixaPagar",
    recurso: "contas_pagar",
    nome: "descricao",
    corta_o_nome: false,
    inteiros: &["centro_custo_id", "conta_id", "fornecedor_id", "conta_financeira_id", "dia_vencimento", "ativo"],
    textos: &["descricao", "valor", "data_inicio", "data_fim", "forma_pagamento"],
};

pub const DESPESA_ANEXO: Modelo = Modelo {
    tabela: "conta_pagar_anexos",
    classe: "App\\Models\\ContaPagarAnexo",
    recurso: "contas_pagar",
    nome: "nome_original",
    corta_o_nome: false,
    inteiros: &["conta_pagar_id", "tamanho"],
    textos: &["tipo", "nome_original", "nome_arquivo", "caminho"],
};

/// Uma conta do Caixa.
pub const CONTA: Modelo = Modelo {
    tabela: "contas_financeiras",
    classe: "App\\Models\\ContaFinanceira",
    recurso: "financeiro",
    nome: "nome",
    corta_o_nome: false,
    inteiros: &["ativo", "dia_fechamento_cartao"],
    textos: &["nome", "tipo", "banco_codigo", "agencia", "numero_conta", "saldo", "limite_cartao"],
};

/// O que entrou e saiu do Caixa.
pub const MOVIMENTACAO: Modelo = Modelo {
    tabela: "movimentacoes_financeiras",
    classe: "App\\Models\\MovimentacaoFinanceira",
    recurso: "financeiro",
    nome: "descricao",
    corta_o_nome: false,
    inteiros: &["conta_financeira_id", "origem_id"],
    textos: &["tipo", "descricao", "valor", "saldo_resultante", "data", "origem_type"],
};

/// `ordem` é posição na tela, não conteúdo. Menos no preço, em que ela decide qual deles vale.
/// O link do T3 é de uma pessoa só, e a auditoria não.
fn fora_da_auditoria(m: &Modelo, campo: &str) -> bool {
    matches!(campo, "id" | "created_at" | "updated_at" | "deleted_at" | "conversa_t3") || (campo == "ordem" && !m.inteiros.contains(&campo))
}

/// A hora que o Laravel gravaria: a de São Paulo, sem fuso e sem fração.
pub fn agora() -> NaiveDateTime {
    let n = Utc::now().with_timezone(&Sao_Paulo).naive_local();
    n.with_nanosecond(0).unwrap_or(n)
}

/// `Str::limit`: corta e põe reticências.
pub fn encurtar(texto: &str, limite: usize) -> String {
    if texto.chars().count() <= limite {
        return texto.to_owned();
    }
    let corte: String = texto.chars().take(limite).collect();
    format!("{}...", corte.trim_end())
}

pub async fn inserir(c: &mut MySqlConnection, quem: &Quem, m: &Modelo, campos: Campos) -> sqlx::Result<Id> {
    let mut mudou = Map::new();
    for (campo, valor) in &campos {
        if !fora_da_auditoria(m, campo) {
            mudou.insert((*campo).into(), json!({"de": null, "para": valor.na_auditoria()}));
        }
    }
    let id = inserir_sem_auditoria(c, m.tabela, campos).await?;
    auditar(c, quem, m, id, "criou", Some(mudou)).await?;
    Ok(id)
}

pub async fn inserir_sem_auditoria(
    c: &mut MySqlConnection,
    tabela: &'static str,
    campos: Campos,
) -> sqlx::Result<Id> {
    let hora = agora();
    let mut q = QueryBuilder::new("INSERT INTO ");
    q.push(tabela).push(" (");
    for (campo, _) in &campos {
        q.push(*campo).push(", ");
    }
    q.push("created_at, updated_at) VALUES (");
    for (_, valor) in campos {
        valor.ligar(&mut q);
        q.push(", ");
    }
    q.push_bind(hora).push(", ").push_bind(hora).push(")");
    Ok(q.build().execute(c).await?.last_insert_id())
}

/// Grava só o que ficou diferente e devolve os campos que mudaram.
/// Nada diferente: não toca na linha nem na auditoria.
pub async fn alterar(
    c: &mut MySqlConnection,
    quem: &Quem,
    m: &Modelo,
    id: Id,
    campos: Campos,
) -> sqlx::Result<Vec<&'static str>> {
    if campos.is_empty() {
        return Ok(vec![]);
    }
    let mut q = QueryBuilder::new("SELECT ");
    for (i, (campo, _)) in campos.iter().enumerate() {
        q.push(if i == 0 { "CAST(" } else { ", CAST(" }).push(*campo).push(" AS CHAR)");
    }
    q.push(" FROM ").push(m.tabela).push(" WHERE id = ").push_bind(id);
    let linha = q.build().fetch_one(&mut *c).await?;

    let mut mudou = Map::new();
    let mut nomes = vec![];
    let mut q = QueryBuilder::new("UPDATE ");
    q.push(m.tabela).push(" SET ");
    for (i, (campo, valor)) in campos.into_iter().enumerate() {
        let antes: Option<String> = linha.try_get(i)?;
        if antes == valor.no_banco() {
            continue;
        }
        if !fora_da_auditoria(m, campo) {
            // O que é segredo para entrar também é para sair.
            let de = if matches!(valor, Valor::Segredo(_)) && antes.is_some() { json!("(oculto)") } else { lido(m, campo, antes) };
            mudou.insert(campo.into(), json!({"de": de, "para": valor.na_auditoria()}));
        }
        nomes.push(campo);
        q.push(campo).push(" = ");
        valor.ligar(&mut q);
        q.push(", ");
    }
    if nomes.is_empty() {
        return Ok(nomes);
    }
    q.push("updated_at = ").push_bind(agora()).push(" WHERE id = ").push_bind(id);
    q.build().execute(&mut *c).await?;
    if !mudou.is_empty() {
        auditar(c, quem, m, id, "alterou", Some(mudou)).await?;
    }
    Ok(nomes)
}

/// Grava todos os campos, mudados ou não: é o que o Laravel faz quando a hora vem sem segundos.
pub async fn regravar(c: &mut MySqlConnection, tabela: &'static str, id: Id, campos: Campos) -> sqlx::Result<()> {
    let mut q = QueryBuilder::new("UPDATE ");
    q.push(tabela).push(" SET ");
    for (campo, valor) in campos {
        q.push(campo).push(" = ");
        valor.ligar(&mut q);
        q.push(", ");
    }
    q.push("updated_at = ").push_bind(agora()).push(" WHERE id = ").push_bind(id);
    q.build().execute(c).await?;
    Ok(())
}

/// Apaga de vez, guardando na auditoria como a linha era.
pub async fn excluir(c: &mut MySqlConnection, quem: &Quem, m: &Modelo, id: Id) -> sqlx::Result<()> {
    auditar_exclusao(c, quem, m, id).await?;
    let mut q = QueryBuilder::new("DELETE FROM ");
    q.push(m.tabela).push(" WHERE id = ").push_bind(id);
    q.build().execute(c).await?;
    Ok(())
}

/// Tira da vista sem apagar: é a exclusão das tabelas que têm `deleted_at`.
pub async fn descartar(c: &mut MySqlConnection, quem: &Quem, m: &Modelo, id: Id) -> sqlx::Result<()> {
    auditar_exclusao(c, quem, m, id).await?;
    let hora = agora();
    let mut q = QueryBuilder::new("UPDATE ");
    q.push(m.tabela).push(" SET deleted_at = ").push_bind(hora).push(", updated_at = ").push_bind(hora);
    q.push(" WHERE id = ").push_bind(id);
    q.build().execute(c).await?;
    Ok(())
}

async fn auditar_exclusao(c: &mut MySqlConnection, quem: &Quem, m: &Modelo, id: Id) -> sqlx::Result<()> {
    let colunas: Vec<&'static str> = m.inteiros.iter().chain(m.textos).copied().collect();
    let mut q = QueryBuilder::new("SELECT ");
    for (i, campo) in colunas.iter().enumerate() {
        q.push(if i == 0 { "CAST(" } else { ", CAST(" }).push(*campo).push(" AS CHAR)");
    }
    q.push(" FROM ").push(m.tabela).push(" WHERE id = ").push_bind(id);
    let linha = q.build().fetch_one(&mut *c).await?;
    let mut era = Map::new();
    for (i, campo) in colunas.iter().enumerate() {
        era.insert((*campo).into(), json!({"de": lido(m, campo, linha.try_get(i)?), "para": null}));
    }
    auditar(c, quem, m, id, "excluiu", Some(era)).await
}

fn lido(m: &Modelo, campo: &str, valor: Option<String>) -> Value {
    match valor {
        Some(v) if m.inteiros.contains(&campo) => v.parse::<i64>().map_or_else(|_| json!(v), |n| json!(n)),
        outro => json!(outro),
    }
}

async fn auditar(
    c: &mut MySqlConnection,
    quem: &Quem,
    m: &Modelo,
    id: Id,
    acao: &'static str,
    alteracoes: Option<Map<String, Value>>,
) -> sqlx::Result<()> {
    let mut q = QueryBuilder::new("SELECT CAST(");
    q.push(m.nome).push(" AS CHAR) FROM ").push(m.tabela).push(" WHERE id = ").push_bind(id);
    let nome: Option<String> = q.build_query_scalar().fetch_one(&mut *c).await?;
    let nome = nome.unwrap_or_default();
    let nome = if m.corta_o_nome { encurtar(&nome, 60) } else { nome };
    anotar(c, quem, m, id, acao, &nome, alteracoes).await
}

/// Uma linha na auditoria. Direto, só para o que não é mudança de uma linha: uma lista de contatos
/// regravada, uma licença liberada do outro lado.
pub async fn anotar(
    c: &mut MySqlConnection,
    quem: &Quem,
    m: &Modelo,
    id: Id,
    acao: &'static str,
    descricao: &str,
    alteracoes: Option<Map<String, Value>>,
) -> sqlx::Result<()> {
    escrever(c, quem, m.recurso, Some((m.classe, id)), acao, descricao, alteracoes).await
}

/// O que não é de um registro só: um fechamento, por exemplo.
pub async fn anotar_solta(c: &mut MySqlConnection, quem: &Quem, recurso: &'static str, acao: &'static str, descricao: &str) -> sqlx::Result<()> {
    escrever(c, quem, recurso, None, acao, descricao, None).await
}

async fn escrever(
    c: &mut MySqlConnection,
    quem: &Quem,
    recurso: &'static str,
    alvo: Option<(&'static str, Id)>,
    acao: &'static str,
    descricao: &str,
    alteracoes: Option<Map<String, Value>>,
) -> sqlx::Result<()> {
    sqlx::query(
        "INSERT INTO auditorias (user_id, usuario_nome, recurso, acao, auditavel_type, auditavel_id, descricao,
                                 alteracoes, ip, agente, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
    )
    .bind(quem.id)
    .bind(&quem.nome)
    .bind(recurso)
    .bind(acao)
    .bind(alvo.map(|a| a.0))
    .bind(alvo.map(|a| a.1))
    .bind(descricao)
    .bind(alteracoes.map(|a| Value::Object(a).to_string()))
    .bind(&quem.ip)
    .bind(quem.agente.chars().take(250).collect::<String>())
    .bind(agora())
    .execute(c)
    .await?;
    Ok(())
}
