//! Despesas: o que a Alfa tem a pagar, o que já saiu e o que se repete todo mês.
//! Espelha `ContaPagarController`, `ContaFixaPagarController`, `ContaPagar::baixar` e `DespesaFixaService`.
//! No dia 1º, quem lança as recorrentes do mês continua sendo o PHP.
//!
//! Diferente do PHP: despesa cancelada não conta como dinheiro a pagar; a já paga não muda de valor nem some sem
//! antes a saída sair do Caixa; o pagamento pode ser desfeito; e um mês da recorrente se lança sem lançar os outros.

use chrono::{Datelike, Months, NaiveDate, NaiveDateTime};
use serde::{Deserialize, Serialize};
use sqlx::mysql::MySqlRow;
use sqlx::{MySqlConnection, Row};

use crate::acoes::{Acao, ArquivoPronto, Erro, Feito, ate, dia, presente, regra};
use crate::banco::{Banco, instante, texto};
use crate::caixa::{Baixado, Origem};
use crate::dominio::{Id, Instante};
use crate::faturamento::Mes;
use crate::funil::dinheiro;
use crate::historia::{self, Campo, Como, Evento};
use crate::receitas::{Anexo, Baixa, BaixaDeVarias, Conta, Nome, Periodo};
use crate::registro::{self, Campos, DESPESA, DESPESA_ANEXO, RECORRENTE, Valor};
use crate::sessao::Quem;

const TETO: usize = 3000;
const EVENTOS: usize = 12;
/// Quantas contas já lançadas a ficha da recorrente mostra.
const LANCADAS: u32 = 24;
/// Sem período escolhido, até onde vai o que ainda não foi lançado.
const MESES_A_FRENTE: u32 = 2;
const DA_DESPESA: &str = "App\\Models\\ContaPagar";
const DA_RECORRENTE: &str = "App\\Models\\ContaFixaPagar";

/// O plano de contas: a conta, e dentro de que grupo ela está.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Categoria {
    pub id: Id,
    pub nome: String,
    pub grupo: String,
    pub ativa: bool,
}

/// Dinheiro sempre em centavos.
#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Despesa {
    pub id: Id,
    pub descricao: String,
    /// "em_aberto", "pago" ou "cancelado".
    pub status: String,
    pub valor: i64,
    pub vencimento: NaiveDate,
    pub pago_em: Option<NaiveDate>,
    pub valor_pago: Option<i64>,
    /// O mês a que pertence, quando nasceu de uma recorrente.
    pub competencia: Option<String>,
    pub forma: Option<String>,
    pub conta: Option<Id>,
    pub fornecedor: Option<Nome>,
    pub documento: Option<String>,
    pub categoria: Option<Id>,
    pub centro: Option<Id>,
    /// De qual recorrente nasceu. Vazio na avulsa, e quando a recorrente foi removida.
    pub recorrente: Option<Id>,
    pub repete: bool,
    pub anexos: i64,
}

/// O que se repete todo mês.
#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Recorrente {
    pub id: Id,
    pub descricao: String,
    pub valor: i64,
    /// Em mês mais curto, vale o último dia dele.
    pub dia: u32,
    pub inicio: NaiveDate,
    pub fim: Option<NaiveDate>,
    pub forma: Option<String>,
    pub ativa: bool,
    pub conta: Option<Id>,
    pub fornecedor: Option<Nome>,
    pub categoria: Option<Id>,
    pub centro: Option<Id>,
    /// A conta do mês de hoje, se já foi lançada.
    pub deste_mes: Option<DoMes>,
}
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct DoMes {
    pub id: Id,
    pub status: String,
    pub vencimento: NaiveDate,
    /// O que saiu, se já foi paga; senão, o que vai sair.
    pub valor: i64,
}

impl Recorrente {
    /// Medida pelo mês inteiro: a que começa no dia 20 já vale para aquele mês.
    pub fn vale_em(&self, mes: Mes) -> bool {
        self.ativa && self.inicio <= mes.fim() && self.fim.is_none_or(|f| f >= mes.comeco())
    }
    pub fn vence_em(&self, mes: Mes) -> NaiveDate {
        mes.comeco().with_day(self.dia.clamp(1, mes.fim().day())).unwrap_or(mes.fim())
    }
}

/// A conta de uma recorrente que ainda não nasceu. Nada disto está gravado.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Prevista {
    pub recorrente: Id,
    pub descricao: String,
    pub fornecedor: Option<Nome>,
    pub categoria: Option<Id>,
    pub centro: Option<Id>,
    pub competencia: String,
    pub vencimento: NaiveDate,
    pub valor: i64,
}

#[derive(Debug, Serialize)]
pub struct Despesas {
    /// Muda quando qualquer despesa, recorrente, conta ou nome da lista muda.
    pub marca: String,
    pub hoje: NaiveDate,
    pub periodo: Periodo,
    /// Tudo o que está em aberto, de qualquer mês, e o que venceu ou foi pago no período.
    pub itens: Vec<Despesa>,
    /// Havia mais do que cabe: ficaram as mais novas.
    pub cortada: bool,
    pub previstas: Vec<Prevista>,
    pub recorrentes: Vec<Recorrente>,
    pub contas: Vec<Conta>,
    pub categorias: Vec<Categoria>,
    pub centros: Vec<Conta>,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Ficha {
    pub despesa: Despesa,
    pub criada_em: Option<Instante>,
    pub anexos: Vec<Anexo>,
    /// Vazio para quem não vê a Auditoria.
    pub historico: Option<Vec<Evento>>,
    pub mais_historico: bool,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct FichaDaRecorrente {
    pub recorrente: Recorrente,
    pub criada_em: Option<Instante>,
    /// As contas que já nasceram dela, as mais novas primeiro.
    pub lancadas: Vec<Despesa>,
    pub historico: Option<Vec<Evento>>,
    pub mais_historico: bool,
}

const COLUNAS: &str = "p.id, p.descricao, CAST(p.status AS CHAR) AS status, CAST(p.valor * 100 AS SIGNED) AS valor, p.data_vencimento, p.data_pagamento,
    CAST(p.valor_pago * 100 AS SIGNED) AS valor_pago, p.competencia, p.forma_pagamento, p.conta_financeira_id, p.fornecedor_id,
    COALESCE(NULLIF(f.nome_fantasia, ''), f.razao_social) AS fornecedor, f.cpf_cnpj AS documento, p.conta_id, p.centro_custo_id, p.conta_fixa_pagar_id,
    p.tipo = 'fixa' AS repete, (SELECT COUNT(*) FROM conta_pagar_anexos a WHERE a.conta_pagar_id = p.id) AS anexos";
const DE_ONDE: &str = "FROM contas_pagar p LEFT JOIN fornecedores f ON f.id = p.fornecedor_id";

fn fornecedor(l: &MySqlRow) -> sqlx::Result<Option<Nome>> {
    let id: Option<Id> = l.try_get("fornecedor_id")?;
    let nome = texto(l, "fornecedor")?;
    Ok(id.map(|id| Nome { id, nome: nome.unwrap_or_else(|| "Cadastro removido".into()) }))
}

fn despesa(l: &MySqlRow) -> sqlx::Result<Despesa> {
    Ok(Despesa {
        id: l.try_get("id")?,
        descricao: l.try_get("descricao")?,
        status: l.try_get("status")?,
        valor: l.try_get("valor")?,
        vencimento: l.try_get("data_vencimento")?,
        pago_em: l.try_get("data_pagamento")?,
        valor_pago: l.try_get("valor_pago")?,
        competencia: texto(l, "competencia")?,
        forma: texto(l, "forma_pagamento")?,
        conta: l.try_get("conta_financeira_id")?,
        fornecedor: fornecedor(l)?,
        documento: texto(l, "documento")?,
        categoria: l.try_get("conta_id")?,
        centro: l.try_get("centro_custo_id")?,
        recorrente: l.try_get("conta_fixa_pagar_id")?,
        repete: l.try_get::<i64, _>("repete")? != 0,
        anexos: l.try_get("anexos")?,
    })
}

/// Cada recorrente com a conta do mês dado. Se houver mais de uma, vale a que não foi cancelada.
async fn recorrentes(c: &mut MySqlConnection, mes: Mes, so: Option<Id>) -> sqlx::Result<Vec<Recorrente>> {
    sqlx::query(
        "SELECT x.id, x.descricao, CAST(x.valor * 100 AS SIGNED) AS valor, CAST(x.dia_vencimento AS SIGNED) AS dia, x.data_inicio, x.data_fim,
                x.forma_pagamento, x.ativo, x.conta_financeira_id, x.fornecedor_id, COALESCE(NULLIF(f.nome_fantasia, ''), f.razao_social) AS fornecedor,
                x.conta_id, x.centro_custo_id, p.id AS do_mes, CAST(p.status AS CHAR) AS status, p.data_vencimento,
                CAST(COALESCE(p.valor_pago, p.valor) * 100 AS SIGNED) AS valor_do_mes
           FROM contas_fixas_pagar x
           LEFT JOIN fornecedores f ON f.id = x.fornecedor_id
           LEFT JOIN contas_pagar p ON p.id = (SELECT q.id FROM contas_pagar q WHERE q.conta_fixa_pagar_id = x.id AND q.competencia = ?
                                                ORDER BY q.status = 'cancelado', q.id LIMIT 1)
          WHERE ? IS NULL OR x.id = ? ORDER BY x.dia_vencimento, x.descricao, x.id",
    )
    .bind(mes.chave())
    .bind(so)
    .bind(so)
    .fetch_all(c)
    .await?
    .iter()
    .map(|l| {
        let deste_mes = match l.try_get::<Option<Id>, _>("do_mes")? {
            Some(id) => Some(DoMes {
                id,
                status: l.try_get("status")?,
                vencimento: l.try_get("data_vencimento")?,
                valor: l.try_get("valor_do_mes")?,
            }),
            None => None,
        };
        Ok(Recorrente {
            id: l.try_get("id")?,
            descricao: l.try_get("descricao")?,
            valor: l.try_get("valor")?,
            dia: l.try_get::<i64, _>("dia")? as u32,
            inicio: l.try_get("data_inicio")?,
            fim: l.try_get("data_fim")?,
            forma: texto(l, "forma_pagamento")?,
            ativa: l.try_get("ativo")?,
            conta: l.try_get("conta_financeira_id")?,
            fornecedor: fornecedor(l)?,
            categoria: l.try_get("conta_id")?,
            centro: l.try_get("centro_custo_id")?,
            deste_mes,
        })
    })
    .collect()
}

/// O que cada recorrente ainda vai lançar no período. Nunca olha para trás do mês de hoje.
pub(crate) fn prever(fixas: &[Recorrente], lancadas: &[(Id, String)], periodo: Periodo, hoje: NaiveDate) -> Vec<Prevista> {
    let atual = Mes::de(hoje);
    let de = periodo.de.unwrap_or(atual.comeco()).max(atual.comeco());
    let teto = Mes::de(hoje + Months::new(12)).fim();
    let ate = periodo.ate.unwrap_or_else(|| Mes::de(hoje + Months::new(MESES_A_FRENTE)).fim()).min(teto);
    let mut saida = vec![];
    let mut mes = Mes::de(de);
    while mes.comeco() <= ate {
        let competencia = mes.chave();
        for x in fixas.iter().filter(|x| x.vale_em(mes) && !lancadas.iter().any(|(id, c)| *id == x.id && *c == competencia)) {
            let vencimento = x.vence_em(mes);
            if (de..=ate).contains(&vencimento) {
                saida.push(Prevista {
                    recorrente: x.id,
                    descricao: x.descricao.clone(),
                    fornecedor: x.fornecedor.clone(),
                    categoria: x.categoria,
                    centro: x.centro,
                    competencia: competencia.clone(),
                    vencimento,
                    valor: x.valor,
                });
            }
        }
        mes = Mes::de(mes.comeco() + Months::new(1));
    }
    saida.sort_by(|a, b| (a.vencimento, &a.descricao, a.recorrente).cmp(&(b.vencimento, &b.descricao, b.recorrente)));
    saida
}

impl Banco {
    pub async fn marca_das_despesas(&self) -> sqlx::Result<String> {
        sqlx::query_scalar(
            "SELECT CONCAT_WS('-',
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, descricao, valor, data_vencimento, data_pagamento, valor_pago, status, tipo,
                   competencia, forma_pagamento, conta_id, centro_custo_id, conta_financeira_id, fornecedor_id, conta_fixa_pagar_id))), 0)) FROM contas_pagar),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, descricao, valor, dia_vencimento, data_inicio, data_fim, forma_pagamento, ativo,
                   conta_id, centro_custo_id, conta_financeira_id, fornecedor_id))), 0)) FROM contas_fixas_pagar),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(MAX(id), 0)) FROM conta_pagar_anexos),
               (SELECT COALESCE(SUM(CRC32(JSON_ARRAY(id, nome_fantasia, razao_social, cpf_cnpj, deleted_at))), 0) FROM fornecedores),
               (SELECT COALESCE(SUM(CRC32(JSON_ARRAY(c.id, c.nome, c.ativo, s.nome, g.nome))), 0)
                  FROM contas c JOIN subcategorias s ON s.id = c.subcategoria_id JOIN categorias g ON g.id = s.categoria_id),
               (SELECT COALESCE(SUM(CRC32(JSON_ARRAY(id, nome, ativo))), 0) FROM centros_custo),
               (SELECT COALESCE(SUM(CRC32(JSON_ARRAY(id, nome, ativo))), 0) FROM contas_financeiras))",
        )
        .fetch_one(self.pool())
        .await
    }

    pub async fn despesas(&self, periodo: Periodo) -> sqlx::Result<Despesas> {
        // Antes de ler: mudança que chegar no meio deixa a marca velha, e a tela lê de novo.
        let marca = self.marca_das_despesas().await?;
        let hoje = registro::agora().date();
        let mut c = self.pool().acquire().await?;
        let tudo = format!("SELECT {COLUNAS} {DE_ONDE} WHERE ? OR p.status = 'em_aberto' OR p.data_vencimento BETWEEN ? AND ?
                OR (p.status = 'pago' AND p.data_pagamento BETWEEN ? AND ?) ORDER BY p.data_vencimento DESC, p.id DESC LIMIT ?");
        let mut itens = sqlx::query(sqlx::AssertSqlSafe(tudo))
            .bind(periodo.de.is_none())
            .bind(periodo.de)
            .bind(periodo.ate)
            .bind(periodo.de)
            .bind(periodo.ate)
            .bind(TETO as u32 + 1)
            .fetch_all(&mut *c)
            .await?
            .iter()
            .map(despesa)
            .collect::<sqlx::Result<Vec<_>>>()?;
        let cortada = itens.len() > TETO;
        itens.truncate(TETO);
        let recorrentes = recorrentes(&mut c, Mes::de(hoje), None).await?;
        let lancadas: Vec<(Id, String)> =
            sqlx::query_as("SELECT conta_fixa_pagar_id, competencia FROM contas_pagar WHERE conta_fixa_pagar_id IS NOT NULL AND competencia >= ?")
                .bind(Mes::de(hoje).chave())
                .fetch_all(&mut *c)
                .await?;
        let previstas = prever(&recorrentes, &lancadas, periodo, hoje);
        let nomes = async |c: &mut MySqlConnection, sql: &'static str| -> sqlx::Result<Vec<Conta>> {
            sqlx::query(sql)
                .fetch_all(c)
                .await?
                .iter()
                .map(|l| Ok(Conta { id: l.try_get("id")?, nome: l.try_get("nome")?, ativa: l.try_get("ativo")? }))
                .collect()
        };
        let contas = nomes(&mut c, "SELECT id, nome, ativo FROM contas_financeiras ORDER BY nome, id").await?;
        let centros = nomes(&mut c, "SELECT id, nome, ativo FROM centros_custo ORDER BY nome, id").await?;
        let categorias = sqlx::query(
            "SELECT c.id, c.nome, c.ativo, IF(s.nome = g.nome, g.nome, CONCAT(g.nome, ' › ', s.nome)) AS grupo
               FROM contas c JOIN subcategorias s ON s.id = c.subcategoria_id JOIN categorias g ON g.id = s.categoria_id ORDER BY g.nome, s.nome, c.nome, c.id",
        )
        .fetch_all(&mut *c)
        .await?
        .iter()
        .map(|l| Ok(Categoria { id: l.try_get("id")?, nome: l.try_get("nome")?, grupo: l.try_get("grupo")?, ativa: l.try_get("ativo")? }))
        .collect::<sqlx::Result<_>>()?;
        Ok(Despesas { marca, hoje, periodo, itens, cortada, previstas, recorrentes, contas, categorias, centros })
    }

    async fn historia_da_despesa(&self, classe: &str, id: Id, campos: &'static [Campo], quem: &Quem) -> sqlx::Result<(Option<Vec<Evento>>, bool)> {
        if !quem.despesas.historico {
            return Ok((None, false));
        }
        let mut h = historia::ler(self, classe, id, EVENTOS, campos).await?;
        let mais = h.len() > EVENTOS;
        h.truncate(EVENTOS);
        Ok((Some(h), mais))
    }

    pub async fn ficha_da_despesa(&self, id: Id, quem: &Quem) -> sqlx::Result<Option<Ficha>> {
        let sql = format!("SELECT {COLUNAS}, CAST(p.created_at AS DATETIME) AS created_at {DE_ONDE} WHERE p.id = ?");
        let Some(l) = sqlx::query(sqlx::AssertSqlSafe(sql)).bind(id).fetch_optional(self.pool()).await? else { return Ok(None) };
        let anexos = sqlx::query(
            "SELECT id, CAST(tipo AS CHAR) AS tipo, nome_original, CAST(tamanho AS SIGNED) AS tamanho, CAST(created_at AS DATETIME) AS created_at
               FROM conta_pagar_anexos WHERE conta_pagar_id = ? ORDER BY id DESC",
        )
        .bind(id)
        .fetch_all(self.pool())
        .await?
        .iter()
        .map(|a| {
            Ok(Anexo {
                id: a.try_get("id")?,
                tipo: a.try_get("tipo")?,
                nome: a.try_get("nome_original")?,
                tamanho: a.try_get("tamanho")?,
                em: a.try_get::<Option<NaiveDateTime>, _>("created_at")?.map(instante),
            })
        })
        .collect::<sqlx::Result<_>>()?;
        let (historico, mais_historico) = self.historia_da_despesa(DA_DESPESA, id, CAMPOS, quem).await?;
        Ok(Some(Ficha {
            despesa: despesa(&l)?,
            criada_em: l.try_get::<Option<NaiveDateTime>, _>("created_at")?.map(instante),
            anexos,
            historico,
            mais_historico,
        }))
    }

    pub async fn ficha_da_recorrente(&self, id: Id, quem: &Quem) -> sqlx::Result<Option<FichaDaRecorrente>> {
        let mut c = self.pool().acquire().await?;
        let Some(recorrente) = recorrentes(&mut c, Mes::de(registro::agora().date()), Some(id)).await?.pop() else { return Ok(None) };
        let criada: Option<Option<NaiveDateTime>> =
            sqlx::query_scalar("SELECT CAST(created_at AS DATETIME) FROM contas_fixas_pagar WHERE id = ?").bind(id).fetch_optional(&mut *c).await?;
        let sql = format!("SELECT {COLUNAS} {DE_ONDE} WHERE p.conta_fixa_pagar_id = ? ORDER BY p.data_vencimento DESC, p.id DESC LIMIT ?");
        let lancadas = sqlx::query(sqlx::AssertSqlSafe(sql))
            .bind(id)
            .bind(LANCADAS)
            .fetch_all(&mut *c)
            .await?
            .iter()
            .map(despesa)
            .collect::<sqlx::Result<_>>()?;
        drop(c);
        let (historico, mais_historico) = self.historia_da_despesa(DA_RECORRENTE, id, CAMPOS_DA_RECORRENTE, quem).await?;
        Ok(Some(FichaDaRecorrente { recorrente, criada_em: criada.flatten().map(instante), lancadas, historico, mais_historico }))
    }

    /// Para o formulário.
    pub async fn fornecedores(&self) -> sqlx::Result<Vec<Nome>> {
        sqlx::query("SELECT id, COALESCE(NULLIF(nome_fantasia, ''), razao_social) AS nome FROM fornecedores WHERE deleted_at IS NULL AND ativo = 1 ORDER BY nome, id")
            .fetch_all(self.pool())
            .await?
            .iter()
            .map(|l| Ok(Nome { id: l.try_get("id")?, nome: l.try_get("nome")? }))
            .collect()
    }

    pub async fn arquivo_da_despesa(&self, id: Id) -> sqlx::Result<Option<(Id, String, String)>> {
        sqlx::query("SELECT conta_pagar_id, caminho, nome_original FROM conta_pagar_anexos WHERE id = ?")
            .bind(id)
            .fetch_optional(self.pool())
            .await?
            .map(|l| Ok((l.try_get("conta_pagar_id")?, l.try_get("caminho")?, l.try_get("nome_original")?)))
            .transpose()
    }
    pub async fn anotar_download_da_despesa(&self, quem: &Quem, despesa: Id, nome: &str) -> sqlx::Result<()> {
        let mut c = self.pool().acquire().await?;
        registro::anotar(&mut c, quem, &DESPESA, despesa, "baixou", nome, None).await
    }
}

const CAMPOS: &[Campo] = &[
    ("descricao", "Descrição", Como::Texto),
    ("valor", "Valor", Como::Dinheiro),
    ("data_vencimento", "Vencimento", Como::Dia),
    ("data_pagamento", "Paga em", Como::Dia),
    ("valor_pago", "Valor pago", Como::Dinheiro),
    ("status", "Situação", Como::Nomes(&[("em_aberto", "Em aberto"), ("pago", "Paga"), ("cancelado", "Cancelada")])),
    ("competencia", "Mês de referência", Como::Mes),
    ("forma_pagamento", "Forma de pagamento", Como::Texto),
    ("conta_financeira_id", "Conta", Como::De("contas_financeiras")),
    ("fornecedor_id", "Fornecedor", Como::De("fornecedores")),
    ("conta_id", "Categoria", Como::De("contas")),
    ("centro_custo_id", "Centro de custo", Como::De("centros_custo")),
];
const CAMPOS_DA_RECORRENTE: &[Campo] = &[
    ("descricao", "Descrição", Como::Texto),
    ("valor", "Valor", Como::Dinheiro),
    ("dia_vencimento", "Dia do vencimento", Como::Texto),
    ("data_inicio", "Começa em", Como::Dia),
    ("data_fim", "Termina em", Como::Dia),
    ("ativo", "Situação", Como::Nomes(&[("0", "Pausada"), ("1", "Ativa")])),
    ("forma_pagamento", "Forma de pagamento", Como::Texto),
    ("conta_financeira_id", "Conta", Como::De("contas_financeiras")),
    ("fornecedor_id", "Fornecedor", Como::De("fornecedores")),
    ("conta_id", "Categoria", Como::De("contas")),
    ("centro_custo_id", "Centro de custo", Como::De("centros_custo")),
];

// ---- o que se grava -------------------------------------------------------------------------

/// Os campos do formulário, da despesa e da recorrente. Ao mudar, o que falta fica como está.
#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default)]
pub struct Dados {
    pub descricao: Option<String>,
    pub valor: Option<i64>,
    #[serde(deserialize_with = "presente")]
    pub fornecedor: Option<Option<Id>>,
    #[serde(deserialize_with = "presente")]
    pub categoria: Option<Option<Id>>,
    #[serde(deserialize_with = "presente")]
    pub centro: Option<Option<Id>>,
    #[serde(deserialize_with = "presente")]
    pub conta: Option<Option<Id>>,
    #[serde(deserialize_with = "presente")]
    pub forma: Option<Option<String>>,
    /// Só da despesa.
    pub vencimento: Option<String>,
    /// Daqui para baixo, só da recorrente.
    pub dia: Option<u32>,
    pub inicio: Option<String>,
    #[serde(deserialize_with = "presente")]
    pub fim: Option<Option<String>>,
    pub ativa: Option<bool>,
}

/// Quais recorrentes viram conta, e de que mês. Sem `recorrentes`, todas as que valem nele.
#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default)]
pub struct Lancar {
    pub mes: String,
    pub recorrentes: Option<Vec<Id>>,
}

/// A despesa trancada, como as regras precisam dela.
struct Trancada {
    descricao: String,
    status: String,
    valor: i64,
    conta: Option<Id>,
    fornecedor: Option<Id>,
    categoria: Option<Id>,
    centro: Option<Id>,
    valor_pago: Option<i64>,
    pago_em: Option<NaiveDate>,
}

impl Trancada {
    fn baixado(&self) -> Baixado<'_> {
        Baixado { conta: self.conta, descricao: &self.descricao, valor: self.valor_pago, data: self.pago_em }
    }
}
fn saida_de(id: Id) -> Origem {
    Origem { tipo: "saida", classe: DA_DESPESA, id }
}

const SUMIU: Erro = Erro::NaoAchou("Esta despesa não existe mais.");
const SUMIU_A_RECORRENTE: Erro = Erro::NaoAchou("Esta recorrente não existe mais.");

impl Acao {
    async fn trancar_despesa(&mut self, id: Id) -> Feito<Trancada> {
        let l = sqlx::query(
            "SELECT descricao, CAST(status AS CHAR) AS status, CAST(valor * 100 AS SIGNED) AS valor, conta_financeira_id, fornecedor_id, conta_id,
                    centro_custo_id, CAST(valor_pago * 100 AS SIGNED) AS valor_pago, data_pagamento
               FROM contas_pagar WHERE id = ? FOR UPDATE",
        )
        .bind(id)
        .fetch_optional(self.conexao())
        .await?
        .ok_or(SUMIU)?;
        Ok(Trancada {
            descricao: l.try_get("descricao")?,
            status: l.try_get("status")?,
            valor: l.try_get("valor")?,
            conta: l.try_get("conta_financeira_id")?,
            fornecedor: l.try_get("fornecedor_id")?,
            categoria: l.try_get("conta_id")?,
            centro: l.try_get("centro_custo_id")?,
            valor_pago: l.try_get("valor_pago")?,
            pago_em: l.try_get("data_pagamento")?,
        })
    }

    /// Trancam-se todas, sempre: é o que impede duas pessoas de lançarem o mesmo mês duas vezes.
    async fn trancar_recorrentes(&mut self) -> Feito<()> {
        sqlx::query("SELECT id FROM contas_fixas_pagar ORDER BY id FOR UPDATE").fetch_all(self.conexao()).await?;
        Ok(())
    }

    async fn recorrente(&mut self, id: Id) -> Feito<Recorrente> {
        let mes = Mes::de(registro::agora().date());
        recorrentes(self.conexao(), mes, Some(id)).await?.pop().ok_or(SUMIU_A_RECORRENTE)
    }

    /// O que a despesa e a recorrente têm em comum.
    async fn colunas_da_despesa(&mut self, d: &mut Dados) -> Feito<Campos> {
        let mut campos: Campos = vec![];
        if let Some(t) = d.descricao.take() {
            let Some(t) = ate(Some(t), 255, "Descrição")? else { return regra("Diga do que é esta despesa.") };
            campos.push(("descricao", t.into()));
        }
        if let Some(v) = d.valor {
            if v <= 0 {
                return regra("Diga o valor.");
            }
            campos.push(("valor", dinheiro(Some(v))?));
        }
        if let Some(f) = d.fornecedor {
            self.confere("SELECT 1 FROM fornecedores WHERE id = ? AND deleted_at IS NULL", f, "Este fornecedor não existe mais.").await?;
            campos.push(("fornecedor_id", f.into()));
        }
        if let Some(c) = d.categoria {
            self.confere("SELECT 1 FROM contas WHERE id = ?", c, "Esta categoria não existe mais.").await?;
            campos.push(("conta_id", c.into()));
        }
        if let Some(c) = d.centro {
            self.confere("SELECT 1 FROM centros_custo WHERE id = ?", c, "Este centro de custo não existe mais.").await?;
            campos.push(("centro_custo_id", c.into()));
        }
        if let Some(c) = d.conta {
            self.confere("SELECT 1 FROM contas_financeiras WHERE id = ? AND ativo = 1", c, "Esta conta não está ativa. Escolha outra.").await?;
            campos.push(("conta_financeira_id", c.into()));
        }
        if let Some(f) = d.forma.take() {
            campos.push(("forma_pagamento", ate(f, 255, "Forma de pagamento")?.into()));
        }
        Ok(campos)
    }

    pub async fn criar_despesa(&mut self, mut d: Dados) -> Feito<Id> {
        d.descricao.get_or_insert_default();
        d.valor.get_or_insert_default();
        let mut campos = self.colunas_da_despesa(&mut d).await?;
        let Some(vence) = dia(d.vencimento, "Vencimento")? else { return regra("Diga quando vence.") };
        campos.push(("data_vencimento", vence.into()));
        campos.push(("tipo", "avulsa".into()));
        let quem = self.quem.clone();
        Ok(registro::inserir(self.conexao(), &quem, &DESPESA, campos).await?)
    }

    pub async fn mudar_despesa(&mut self, id: Id, mut d: Dados) -> Feito<()> {
        let era = self.trancar_despesa(id).await?;
        // O dinheiro já saiu do Caixa com aquele valor e daquela conta: mudar só aqui faria os dois discordarem.
        if era.status == "pago" && (d.valor.is_some_and(|v| v != era.valor) || d.conta.is_some_and(|c| c != era.conta)) {
            return regra("Esta despesa já foi paga. Para mudar o valor ou a conta, desfaça o pagamento antes.");
        }
        if era.status == "pago" && d.descricao.is_some() {
            self.amarrar_no_caixa(saida_de(id), era.baixado()).await?;
        }
        // O que não mudou não é conferido: pode ter saído do cadastro depois.
        d.conta = d.conta.filter(|c| *c != era.conta);
        d.fornecedor = d.fornecedor.filter(|c| *c != era.fornecedor);
        d.categoria = d.categoria.filter(|c| *c != era.categoria);
        d.centro = d.centro.filter(|c| *c != era.centro);
        let mut campos = self.colunas_da_despesa(&mut d).await?;
        if let Some(v) = d.vencimento {
            let Some(v) = dia(Some(v), "Vencimento")? else { return regra("Diga quando vence.") };
            campos.push(("data_vencimento", v.into()));
        }
        let quem = self.quem.clone();
        registro::alterar(self.conexao(), &quem, &DESPESA, id, campos).await?;
        Ok(())
    }

    /// Sai do Caixa e do que está em aberto. As duas coisas ou nenhuma.
    pub async fn pagar_despesa(&mut self, id: Id, b: Baixa) -> Feito<()> {
        let r = self.trancar_despesa(id).await?;
        match r.status.as_str() {
            "em_aberto" => {}
            "pago" => return regra("Esta despesa já foi paga."),
            _ => return regra("Esta despesa está cancelada. Reabra antes de pagar."),
        }
        let hoje = registro::agora().date();
        let data = dia(b.data, "Data do pagamento")?.unwrap_or(hoje);
        if data > hoje {
            return regra("O dia do pagamento não pode ser depois de hoje.");
        }
        let valor = b.valor.unwrap_or(r.valor);
        if valor <= 0 {
            return regra(format!("Diga quanto saiu em «{}».", r.descricao));
        }
        let Some(conta) = b.conta.or(r.conta) else { return regra("Escolha a conta de onde o dinheiro saiu.") };
        self.trancar_contas(vec![conta]).await?;
        if b.conta.is_some_and(|c| Some(c) != r.conta) {
            self.confere("SELECT 1 FROM contas_financeiras WHERE id = ? AND ativo = 1", b.conta, "Esta conta não está ativa. Escolha outra.").await?;
        }
        let quem = self.quem.clone();
        let campos = vec![
            ("conta_financeira_id", conta.into()),
            ("status", "pago".into()),
            ("valor_pago", dinheiro(Some(valor))?),
            ("data_pagamento", data.into()),
        ];
        registro::alterar(self.conexao(), &quem, &DESPESA, id, campos).await?;
        self.lancar_no_caixa(saida_de(id), conta, r.descricao, valor, data).await
    }

    /// Ou saem todas, ou nenhuma.
    pub async fn pagar_despesas(&mut self, b: BaixaDeVarias) -> Feito<usize> {
        let mut ids = b.ids;
        ids.sort_unstable();
        ids.dedup();
        if ids.is_empty() {
            return regra("Escolha ao menos uma despesa.");
        }
        if ids.len() > 500 {
            return regra("Escolha até 500 despesas por vez.");
        }
        let mut contas = vec![];
        for &id in &ids {
            contas.extend(self.trancar_despesa(id).await?.conta.or(b.conta));
        }
        self.trancar_contas(contas).await?;
        for &id in &ids {
            let r = self.trancar_despesa(id).await?;
            if r.status != "em_aberto" {
                return regra(format!("«{}» não está mais em aberto. Confira a lista e marque de novo.", r.descricao));
            }
            let conta = if r.conta.is_none() { b.conta } else { None };
            self.pagar_despesa(id, Baixa { valor: None, data: b.data.clone(), conta }).await?;
        }
        Ok(ids.len())
    }

    /// Volta a ficar em aberto, e a saída é tirada do Caixa. `true` se havia uma.
    pub async fn desfazer_pagamento(&mut self, id: Id) -> Feito<bool> {
        let r = self.trancar_despesa(id).await?;
        if r.status != "pago" {
            return regra("Esta despesa não está paga.");
        }
        self.trancar_contas(r.conta.into_iter().collect()).await?;
        let saida = match r.conta {
            // Sem conta, quase sempre foi paga por fora (as do Gestor) e nunca passou pelo Caixa daqui. Mas o PHP
            // deixa apagar a conta de uma já paga, e aí a saída continua lá: deixada, a baixa seguinte sairia em dobro.
            None => match self.achar_a_saida_sem_conta(saida_de(id), r.baixado()).await?[..] {
                [] => None,
                [uma] => Some(uma),
                _ => return regra("Há mais de uma saída no Caixa que pode ser desta despesa. Nada foi mudado."),
            },
            Some(conta) => match self.achar_no_caixa(saida_de(id), r.baixado()).await? {
                Some(saida) => Some((saida, conta)),
                None => return regra("Não achei no Caixa a saída desta despesa. Nada foi mudado."),
            },
        };
        let quem = self.quem.clone();
        let campos = vec![("status", "em_aberto".into()), ("valor_pago", Valor::Nulo), ("data_pagamento", Valor::Nulo)];
        registro::alterar(self.conexao(), &quem, &DESPESA, id, campos).await?;
        if let Some((saida, conta)) = saida {
            self.tirar_do_caixa(saida, conta).await?;
        }
        Ok(saida.is_some())
    }

    /// `true` cancela o que está em aberto; `false` reabre o que foi cancelado.
    pub async fn cancelar_despesa(&mut self, id: Id, cancelar: bool) -> Feito<()> {
        let r = self.trancar_despesa(id).await?;
        let (de, para) = if cancelar { ("em_aberto", "cancelado") } else { ("cancelado", "em_aberto") };
        if r.status != de {
            return regra(match (cancelar, r.status.as_str()) {
                (true, "pago") => "Esta despesa já foi paga. Desfaça o pagamento antes de cancelar.",
                (true, _) => "Esta despesa já está cancelada.",
                _ => "Esta despesa não está cancelada.",
            });
        }
        let quem = self.quem.clone();
        registro::alterar(self.conexao(), &quem, &DESPESA, id, vec![("status", para.into())]).await?;
        Ok(())
    }

    /// Devolve os arquivos a apagar da pasta depois que a ação valer.
    pub async fn excluir_despesa(&mut self, id: Id) -> Feito<Vec<String>> {
        if self.trancar_despesa(id).await?.status == "pago" {
            return regra("Esta despesa já foi paga. Desfaça o pagamento antes de remover.");
        }
        let caminhos = sqlx::query_scalar("SELECT caminho FROM conta_pagar_anexos WHERE conta_pagar_id = ?").bind(id).fetch_all(self.conexao()).await?;
        let quem = self.quem.clone();
        registro::excluir(self.conexao(), &quem, &DESPESA, id).await?;
        Ok(caminhos)
    }

    // ---- as que se repetem ----

    /// O que só a recorrente tem. `era`: o que vale para o que não veio.
    fn colunas_da_recorrente(d: Dados, era: Option<&Recorrente>) -> Feito<Campos> {
        let mut campos: Campos = vec![];
        if let Some(v) = d.dia {
            if !(1..=31).contains(&v) {
                return regra("O dia do vencimento vai de 1 a 31.");
            }
            campos.push(("dia_vencimento", v.into()));
        }
        let mut inicio = era.map(|e| e.inicio);
        if let Some(t) = d.inicio {
            inicio = dia(Some(t), "Começa em")?;
            let Some(t) = inicio else { return regra("Diga quando começa.") };
            campos.push(("data_inicio", t.into()));
        }
        let mut fim = era.and_then(|e| e.fim);
        if let Some(t) = d.fim {
            fim = dia(t, "Termina em")?;
            campos.push(("data_fim", fim.into()));
        }
        if let (Some(i), Some(f)) = (inicio, fim)
            && f < i
        {
            return regra("O fim não pode ser antes do começo.");
        }
        if let Some(a) = d.ativa {
            campos.push(("ativo", a.into()));
        }
        Ok(campos)
    }

    /// Já lança a conta deste mês, se a recorrente vale nele: senão a despesa só apareceria no dia 1º. Só a dela.
    pub async fn criar_recorrente(&mut self, mut d: Dados) -> Feito<(Id, Option<Id>)> {
        d.descricao.get_or_insert_default();
        d.valor.get_or_insert_default();
        d.dia.get_or_insert_default();
        d.inicio.get_or_insert_default();
        d.ativa = Some(true);
        let mut campos = self.colunas_da_despesa(&mut d).await?;
        campos.extend(Self::colunas_da_recorrente(d, None)?);
        self.trancar_recorrentes().await?;
        let quem = self.quem.clone();
        let id = registro::inserir(self.conexao(), &quem, &RECORRENTE, campos).await?;
        let x = self.recorrente(id).await?;
        let lancada = self.lancar_uma(&x, Mes::de(registro::agora().date())).await?;
        Ok((id, lancada))
    }

    /// Vale para as contas que ainda vão nascer. As que já nasceram ficam como estão.
    pub async fn mudar_recorrente(&mut self, id: Id, mut d: Dados) -> Feito<()> {
        self.trancar_recorrentes().await?;
        let era = self.recorrente(id).await?;
        d.conta = d.conta.filter(|c| *c != era.conta);
        d.fornecedor = d.fornecedor.filter(|f| *f != era.fornecedor.as_ref().map(|x| x.id));
        d.categoria = d.categoria.filter(|c| *c != era.categoria);
        d.centro = d.centro.filter(|c| *c != era.centro);
        let mut campos = self.colunas_da_despesa(&mut d).await?;
        campos.extend(Self::colunas_da_recorrente(d, Some(&era))?);
        let quem = self.quem.clone();
        registro::alterar(self.conexao(), &quem, &RECORRENTE, id, campos).await?;
        Ok(())
    }

    /// As contas que nasceram dela continuam na lista.
    pub async fn excluir_recorrente(&mut self, id: Id) -> Feito<()> {
        self.trancar_recorrentes().await?;
        self.recorrente(id).await?;
        let quem = self.quem.clone();
        registro::excluir(self.conexao(), &quem, &RECORRENTE, id).await?;
        Ok(())
    }

    /// Transforma as previstas de um mês em contas de verdade. As que já existem ficam de fora.
    pub async fn lancar_recorrentes(&mut self, l: Lancar) -> Feito<Vec<Id>> {
        let Some(mes) = Mes::ler(&l.mes) else { return regra("Escolha um mês válido.") };
        let hoje = registro::agora().date();
        if mes < Mes::de(hoje) || mes > Mes::de(hoje + Months::new(12)) {
            return regra("Dá para lançar deste mês até um ano à frente.");
        }
        self.trancar_recorrentes().await?;
        let mut lancadas = vec![];
        for x in recorrentes(self.conexao(), mes, None).await? {
            if l.recorrentes.as_ref().is_none_or(|ids| ids.contains(&x.id)) {
                lancadas.extend(self.lancar_uma(&x, mes).await?);
            }
        }
        if lancadas.is_empty() {
            return regra("Nada a lançar: a conta desse mês já existe, ou a recorrente está pausada ou terminou.");
        }
        Ok(lancadas)
    }

    /// Quem chama já trancou as recorrentes. Esta leitura também tranca, para enxergar o que outra pessoa acabou de lançar.
    async fn lancar_uma(&mut self, x: &Recorrente, mes: Mes) -> Feito<Option<Id>> {
        let ja: Option<Id> = sqlx::query_scalar("SELECT id FROM contas_pagar WHERE conta_fixa_pagar_id = ? AND competencia = ? LIMIT 1 FOR UPDATE")
            .bind(x.id)
            .bind(mes.chave())
            .fetch_optional(self.conexao())
            .await?;
        if ja.is_some() || !x.vale_em(mes) {
            return Ok(None);
        }
        let campos = vec![
            ("conta_fixa_pagar_id", x.id.into()),
            ("centro_custo_id", x.centro.into()),
            ("conta_id", x.categoria.into()),
            ("fornecedor_id", x.fornecedor.as_ref().map(|f| f.id).into()),
            ("conta_financeira_id", x.conta.into()),
            ("descricao", x.descricao.clone().into()),
            ("valor", dinheiro(Some(x.valor))?),
            ("data_vencimento", x.vence_em(mes).into()),
            ("status", "em_aberto".into()),
            ("tipo", "fixa".into()),
            ("competencia", mes.chave().into()),
            ("forma_pagamento", x.forma.clone().into()),
        ];
        let quem = self.quem.clone();
        Ok(Some(registro::inserir(self.conexao(), &quem, &DESPESA, campos).await?))
    }

    // ---- anexos ----

    pub async fn anexar_a_despesa(&mut self, id: Id, tipo: &str, arquivos: &[ArquivoPronto]) -> Feito<()> {
        if !["nf", "boleto"].contains(&tipo) {
            return regra("Diga se é nota fiscal ou boleto.");
        }
        self.trancar_despesa(id).await?;
        let quem = self.quem.clone();
        for a in arquivos {
            let campos = vec![
                ("tipo", tipo.into()),
                ("nome_original", a.nome_original.clone().into()),
                ("nome_arquivo", a.nome_arquivo.clone().into()),
                ("caminho", a.caminho.clone().into()),
                ("tamanho", (a.tamanho as i64).into()),
                ("conta_pagar_id", id.into()),
            ];
            registro::inserir(self.conexao(), &quem, &DESPESA_ANEXO, campos).await?;
        }
        Ok(())
    }

    pub async fn excluir_anexo_da_despesa(&mut self, id: Id) -> Feito<Vec<String>> {
        let caminho: String = sqlx::query_scalar("SELECT caminho FROM conta_pagar_anexos WHERE id = ? FOR UPDATE")
            .bind(id)
            .fetch_optional(self.conexao())
            .await?
            .ok_or(Erro::NaoAchou("Este anexo não existe mais."))?;
        let quem = self.quem.clone();
        registro::excluir(self.conexao(), &quem, &DESPESA_ANEXO, id).await?;
        Ok(vec![caminho])
    }
}

#[cfg(test)]
mod testes {
    use super::*;

    fn d(t: &str) -> NaiveDate {
        t.parse().unwrap()
    }
    fn fixa(id: Id, dia: u32, inicio: &str, fim: Option<&str>) -> Recorrente {
        Recorrente { id, descricao: format!("F{id}"), valor: 100, dia, inicio: d(inicio), fim: fim.map(d), ativa: true, ..Recorrente::default() }
    }

    #[test]
    fn a_vigencia_e_o_dia() {
        let mes = |t: &str| Mes::ler(t).unwrap();
        let x = fixa(1, 31, "2026-02-20", Some("2026-04-01"));
        // Começa no dia 20 e termina no dia 1º: os dois meses valem inteiros.
        for (m, vale) in [("2026-01", false), ("2026-02", true), ("2026-04", true), ("2026-05", false)] {
            assert_eq!(x.vale_em(mes(m)), vale, "{m}");
        }
        assert!(!Recorrente { ativa: false, ..x.clone() }.vale_em(mes("2026-03")));
        for (m, vence) in [("2026-02", "2026-02-28"), ("2028-02", "2028-02-29"), ("2026-04", "2026-04-30"), ("2026-03", "2026-03-31")] {
            assert_eq!(x.vence_em(mes(m)), d(vence));
        }
    }

    #[test]
    fn as_previstas() {
        let fixas = [fixa(1, 5, "2026-01-01", None), fixa(2, 30, "2026-01-01", Some("2027-01-15")), fixa(3, 10, "2027-02-01", None)];
        let ja = [(1, "2026-12".to_owned())];
        let ver = |de: Option<&str>, ate: Option<&str>| {
            prever(&fixas, &ja, Periodo { de: de.map(d), ate: ate.map(d) }, d("2026-12-31")).iter().map(|p| (p.recorrente, p.vencimento.to_string())).collect::<Vec<_>>()
        };
        let e = |id: Id, t: &str| (id, t.to_owned());
        assert_eq!(ver(Some("2026-12-01"), Some("2026-12-31")), [e(2, "2026-12-30")]);
        assert_eq!(ver(Some("2026-11-01"), Some("2026-11-30")), [], "o mês que passou não tem previsão");
        assert_eq!(ver(None, None), [e(2, "2026-12-30"), e(1, "2027-01-05"), e(2, "2027-01-30"), e(1, "2027-02-05"), e(3, "2027-02-10")]);
        assert_eq!(ver(Some("2027-02-06"), Some("2027-02-20")), [e(3, "2027-02-10")]);
    }
}
