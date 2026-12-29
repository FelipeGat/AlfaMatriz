//! Receitas: o que a Alfa tem a receber, o que já entrou e o que ainda vai ser cobrado.
//! Espelha `CobrancaController` e `Cobranca::baixar`. O boleto continua no PHP, que emite, confere de hora em
//! hora e dá baixa no que foi pago.
//!
//! Diferente do PHP: cobrança cancelada não conta como dinheiro a receber; receita já recebida não muda de valor
//! nem some sem antes a entrada sair do Caixa; e o recebimento pode ser desfeito.

use std::collections::HashMap;

use chrono::{Datelike, Months, NaiveDate, NaiveDateTime};
use serde::{Deserialize, Serialize};
use serde_json::Value;
use sqlx::{MySqlConnection, Row};

use crate::acoes::{Acao, ArquivoPronto, Erro, Feito, ate, dia, presente, regra};
use crate::banco::{Banco, instante, texto};
use crate::dominio::{Id, Instante};
use crate::faturamento::{self, Linha, Mes, do_detalhamento, em_reais};
use crate::funil::dinheiro;
use crate::registro::{self, COBRANCA, COBRANCA_ANEXO, Campos, MOVIMENTACAO, Valor};
use crate::sessao::Quem;

/// Mais que isso numa tela só ninguém lê, e o navegador engasga.
const TETO: usize = 3000;
const EVENTOS: usize = 12;
/// Sem período escolhido, até onde vai o que ainda não foi cobrado.
const MESES_A_FRENTE: u32 = 2;
const DA_COBRANCA: &str = "App\\Models\\Cobranca";

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Nome {
    pub id: Id,
    pub nome: String,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Conta {
    pub id: Id,
    pub nome: String,
    pub ativa: bool,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Boleto {
    /// A palavra do Mercado Pago: "pending", "approved", "cancelled", "rejected"…
    pub status: Option<String>,
    pub url: Option<String>,
}

/// Dinheiro sempre em centavos.
#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Receita {
    pub id: Id,
    pub descricao: String,
    /// "locacao_sistema", "locacao_cliente", "avulsa" ou "direta".
    pub tipo: String,
    /// "pendente", "pago" ou "cancelado".
    pub status: String,
    pub valor: i64,
    pub vencimento: NaiveDate,
    pub pago_em: Option<NaiveDate>,
    pub valor_pago: Option<i64>,
    pub competencia: Option<String>,
    pub forma: Option<String>,
    pub conta: Option<Id>,
    pub revenda: Option<Nome>,
    pub cliente: Option<Nome>,
    pub documento: Option<String>,
    pub sistema: Option<Id>,
    pub boleto: Option<Boleto>,
    pub anexos: i64,
}

/// O que o fechamento do mês vai cobrar, pela conta de hoje. Nada disto está gravado.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Prevista {
    pub revenda: Nome,
    pub competencia: String,
    pub vencimento: NaiveDate,
    pub valor: i64,
}

#[derive(Debug, Serialize)]
pub struct Receitas {
    /// Muda quando qualquer receita, conta ou preço muda.
    pub marca: String,
    pub hoje: NaiveDate,
    pub periodo: Periodo,
    /// Tudo o que está em aberto, de qualquer mês, e o que venceu ou foi recebido no período.
    pub itens: Vec<Receita>,
    /// Havia mais do que cabe: ficaram as mais novas.
    pub cortada: bool,
    pub previstas: Vec<Prevista>,
    pub contas: Vec<Conta>,
}

/// De quando a quando. Sem as pontas, são todos os meses.
#[derive(Debug, Clone, Copy, PartialEq, Serialize)]
pub struct Periodo {
    pub de: Option<NaiveDate>,
    pub ate: Option<NaiveDate>,
}

/// O que veio no endereço. Torto ou vazio, é o mês de hoje.
#[derive(Debug, Default, Deserialize)]
#[serde(default)]
pub struct Quando {
    pub mes: String,
    pub de: String,
    pub ate: String,
}

impl Quando {
    pub fn periodo(&self, hoje: NaiveDate) -> Periodo {
        if self.mes == "todos" {
            return Periodo { de: None, ate: None };
        }
        if let (Ok(a), Ok(b)) = (self.de.parse::<NaiveDate>(), self.ate.parse::<NaiveDate>())
            && [a, b].iter().all(|d| (2000..2100).contains(&d.year()))
        {
            return Periodo { de: Some(a.min(b)), ate: Some(a.max(b)) };
        }
        let mes = Mes::ler(&self.mes).unwrap_or_else(|| Mes::de(hoje));
        Periodo { de: Some(mes.comeco()), ate: Some(mes.fim()) }
    }
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Anexo {
    pub id: Id,
    /// "nf" ou "boleto".
    pub tipo: String,
    pub nome: String,
    pub tamanho: i64,
    pub em: Option<Instante>,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Mudou {
    pub campo: String,
    pub de: Option<String>,
    pub para: Option<String>,
}
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Evento {
    pub acao: String,
    pub por: String,
    pub em: NaiveDateTime,
    /// O arquivo que alguém baixou.
    pub arquivo: Option<String>,
    pub mudou: Vec<Mudou>,
}

/// O que só a ficha aberta mostra.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Ficha {
    pub receita: Receita,
    pub criada_em: Option<Instante>,
    pub linha_digitavel: Option<String>,
    pub boleto_emitido_em: Option<Instante>,
    pub boleto_conferido_em: Option<Instante>,
    pub boleto_erro: Option<String>,
    /// A revenda paga por cliente: o boleto dela sai sozinho.
    pub boleto_automatico: bool,
    /// De que produtos o valor é feito, quando a cobrança saiu do fechamento.
    pub linhas: Vec<Linha>,
    pub anexos: Vec<Anexo>,
    /// Vazio para quem não vê a Auditoria.
    pub historico: Option<Vec<Evento>>,
    pub mais_historico: bool,
}

/// O que se escolhe no formulário.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct DaRevenda {
    pub id: Id,
    pub nome: String,
    pub revenda: Option<Id>,
    /// A conta em que ela costuma pagar.
    pub conta: Option<Id>,
}
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Listas {
    pub revendas: Vec<DaRevenda>,
    pub clientes: Vec<DaRevenda>,
    pub sistemas: Vec<Nome>,
}

const COLUNAS: &str = "b.id, b.descricao, CAST(b.tipo AS CHAR) AS tipo, CAST(b.status AS CHAR) AS status, CAST(b.valor * 100 AS SIGNED) AS valor,
    b.data_vencimento, b.data_pagamento, CAST(b.valor_pago * 100 AS SIGNED) AS valor_pago, b.competencia, b.forma_pagamento, b.conta_financeira_id,
    b.revenda_id, r.nome AS revenda, b.cliente_id, c.nome AS cliente, COALESCE(NULLIF(r.cnpj, ''), c.cpf_cnpj) AS documento, b.sistema_id,
    b.mp_payment_id IS NOT NULL AS tem_boleto, b.mp_status, b.mp_ticket_url,
    (SELECT COUNT(*) FROM cobranca_anexos a WHERE a.cobranca_id = b.id) AS anexos";
const DE_ONDE: &str = "FROM cobrancas b LEFT JOIN revendas r ON r.id = b.revenda_id LEFT JOIN clientes c ON c.id = b.cliente_id";

fn receita(l: &sqlx::mysql::MySqlRow) -> sqlx::Result<Receita> {
    let nome = |id: &str, coluna: &str| -> sqlx::Result<Option<Nome>> {
        Ok(l.try_get::<Option<Id>, _>(id)?.map(|id| Nome { id, nome: texto(l, coluna).ok().flatten().unwrap_or_else(|| "Cadastro removido".into()) }))
    };
    Ok(Receita {
        id: l.try_get("id")?,
        descricao: l.try_get("descricao")?,
        tipo: l.try_get("tipo")?,
        status: l.try_get("status")?,
        valor: l.try_get("valor")?,
        vencimento: l.try_get("data_vencimento")?,
        pago_em: l.try_get("data_pagamento")?,
        valor_pago: l.try_get("valor_pago")?,
        competencia: texto(l, "competencia")?,
        forma: texto(l, "forma_pagamento")?,
        conta: l.try_get("conta_financeira_id")?,
        revenda: nome("revenda_id", "revenda")?,
        cliente: nome("cliente_id", "cliente")?,
        documento: texto(l, "documento")?,
        sistema: l.try_get("sistema_id")?,
        boleto: if l.try_get::<i64, _>("tem_boleto")? != 0 {
            Some(Boleto { status: texto(l, "mp_status")?, url: texto(l, "mp_ticket_url")?.filter(|u| u.starts_with("https://")) })
        } else {
            None
        },
        anexos: l.try_get("anexos")?,
    })
}

/// O que cada fechamento ainda por fazer vai cobrar, de `de` a `ate`. Nunca olha para trás do mês de hoje.
async fn previstas(c: &mut MySqlConnection, periodo: Periodo, hoje: NaiveDate) -> sqlx::Result<Vec<Prevista>> {
    let atual = Mes::de(hoje);
    let de = periodo.de.unwrap_or(atual.comeco()).max(atual.comeco());
    let teto = Mes::de(hoje + Months::new(12)).fim();
    let ate = periodo.ate.unwrap_or_else(|| Mes::de(hoje + Months::new(MESES_A_FRENTE)).fim()).min(teto);
    let mut saida = vec![];
    // Cada mês vence no seguinte: começa um antes.
    let mut mes = Mes::de(de - Months::new(1));
    while mes.comeco() <= ate {
        for (id, nome, vencimento, valor) in faturamento::por_cobrar(c, mes).await? {
            if (de..=ate).contains(&vencimento) {
                saida.push(Prevista { revenda: Nome { id, nome }, competencia: mes.chave(), vencimento, valor });
            }
        }
        mes = Mes::de(mes.comeco() + Months::new(1));
    }
    saida.sort_by(|a, b| (a.vencimento, &a.revenda.nome).cmp(&(b.vencimento, &b.revenda.nome)));
    Ok(saida)
}

impl Banco {
    /// `faturamento` é a marca do Faturamento: é dela que saem as previstas.
    pub async fn marca_das_receitas(&self, faturamento: &str) -> sqlx::Result<String> {
        let daqui: String = sqlx::query_scalar(
            "SELECT CONCAT_WS('-',
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, revenda_id, cliente_id, sistema_id, conta_financeira_id, descricao, valor,
                   data_vencimento, data_pagamento, valor_pago, status, tipo, competencia, forma_pagamento, mp_payment_id, mp_status, mp_ticket_url,
                   mp_erro))), 0)) FROM cobrancas),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(MAX(id), 0)) FROM cobranca_anexos),
               (SELECT COALESCE(SUM(CRC32(JSON_ARRAY(id, nome, ativo))), 0) FROM contas_financeiras))",
        )
        .fetch_one(self.pool())
        .await?;
        Ok(format!("{daqui}_{faturamento}"))
    }

    pub async fn receitas(&self, periodo: Periodo) -> sqlx::Result<Receitas> {
        // Antes de ler: mudança que chegar no meio deixa a marca velha, e a tela lê de novo.
        let marca = self.marca_das_receitas(&self.marca_do_faturamento().await?).await?;
        let hoje = registro::agora().date();
        let mut c = self.pool().acquire().await?;
        let tudo = format!("SELECT {COLUNAS} {DE_ONDE} WHERE ? OR b.status = 'pendente' OR b.data_vencimento BETWEEN ? AND ?
                OR (b.status = 'pago' AND b.data_pagamento BETWEEN ? AND ?) ORDER BY b.data_vencimento DESC, b.id DESC LIMIT ?");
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
            .map(receita)
            .collect::<sqlx::Result<Vec<_>>>()?;
        let cortada = itens.len() > TETO;
        itens.truncate(TETO);
        let previstas = previstas(&mut c, periodo, hoje).await?;
        let contas = sqlx::query("SELECT id, nome, ativo FROM contas_financeiras ORDER BY nome, id")
            .fetch_all(&mut *c)
            .await?
            .iter()
            .map(|l| Ok(Conta { id: l.try_get("id")?, nome: l.try_get("nome")?, ativa: l.try_get("ativo")? }))
            .collect::<sqlx::Result<_>>()?;
        Ok(Receitas { marca, hoje, periodo, itens, cortada, previstas, contas })
    }

    pub async fn ficha_da_receita(&self, id: Id, quem: &Quem) -> sqlx::Result<Option<Ficha>> {
        let sql = format!("SELECT {COLUNAS}, b.detalhamento, b.mp_linha_digitavel, b.mp_erro, COALESCE(r.cobranca_por_cliente, 0) AS por_cliente,
                CAST(b.created_at AS DATETIME) AS created_at, CAST(b.mp_emitido_em AS DATETIME) AS mp_emitido_em,
                CAST(b.mp_conferido_em AS DATETIME) AS mp_conferido_em {DE_ONDE} WHERE b.id = ?");
        let Some(l) = sqlx::query(sqlx::AssertSqlSafe(sql)).bind(id).fetch_optional(self.pool()).await? else { return Ok(None) };
        let conhecidos: HashMap<String, (Id, String, Option<String>)> = sqlx::query("SELECT id, nome, slug, unidade_cobranca FROM sistemas")
            .fetch_all(self.pool())
            .await?
            .iter()
            .map(|l| Ok((l.try_get("nome")?, (l.try_get("id")?, l.try_get("slug")?, texto(l, "unidade_cobranca")?))))
            .collect::<sqlx::Result<_>>()?;
        let mut linhas = do_detalhamento(texto(&l, "detalhamento")?, &conhecidos);
        for x in &mut linhas {
            x.marca = self.icone(&x.slug);
        }
        let anexos = sqlx::query("SELECT id, tipo, nome_original, tamanho, CAST(created_at AS DATETIME) AS created_at FROM cobranca_anexos WHERE cobranca_id = ? ORDER BY id DESC")
            .bind(id)
            .fetch_all(self.pool())
            .await?
            .iter()
            .map(|a| {
                Ok(Anexo {
                    id: a.try_get("id")?,
                    tipo: a.try_get("tipo")?,
                    nome: a.try_get("nome_original")?,
                    tamanho: a.try_get::<u32, _>("tamanho")?.into(),
                    em: a.try_get::<Option<NaiveDateTime>, _>("created_at")?.map(instante),
                })
            })
            .collect::<sqlx::Result<_>>()?;
        let mut historico = if quem.receitas.historico { Some(self.historico_da_receita(id).await?) } else { None };
        let mais_historico = historico.as_ref().is_some_and(|h| h.len() > EVENTOS);
        if let Some(h) = &mut historico {
            h.truncate(EVENTOS);
        }
        let hora = |coluna: &str| -> sqlx::Result<Option<Instante>> { Ok(l.try_get::<Option<NaiveDateTime>, _>(coluna)?.map(instante)) };
        Ok(Some(Ficha {
            receita: receita(&l)?,
            criada_em: hora("created_at")?,
            linha_digitavel: texto(&l, "mp_linha_digitavel")?,
            boleto_emitido_em: hora("mp_emitido_em")?,
            boleto_conferido_em: hora("mp_conferido_em")?,
            boleto_erro: texto(&l, "mp_erro")?,
            boleto_automatico: l.try_get::<i64, _>("por_cliente")? != 0,
            linhas,
            anexos,
            historico,
            mais_historico,
        }))
    }

    /// A conferência do boleto grava a hora dela de hora em hora: isso não é alguém mexendo, e enterrava o resto.
    async fn historico_da_receita(&self, id: Id) -> sqlx::Result<Vec<Evento>> {
        let contas: HashMap<String, String> = sqlx::query("SELECT id, nome FROM contas_financeiras")
            .fetch_all(self.pool())
            .await?
            .iter()
            .map(|l| Ok((l.try_get::<Id, _>("id")?.to_string(), l.try_get("nome")?)))
            .collect::<sqlx::Result<_>>()?;
        sqlx::query(
            "SELECT acao, descricao, usuario_nome, CAST(alteracoes AS CHAR) AS alteracoes, CAST(created_at AS DATETIME) AS quando
               FROM auditorias
              WHERE auditavel_type = ? AND auditavel_id = ?
                AND NOT (COALESCE(JSON_LENGTH(alteracoes), 0) = 1 AND JSON_CONTAINS_PATH(alteracoes, 'one', '$.mp_conferido_em'))
              ORDER BY created_at DESC, id DESC LIMIT ?",
        )
        .bind(DA_COBRANCA)
        .bind(id)
        .bind(EVENTOS as u32 + 1)
        .fetch_all(self.pool())
        .await?
        .iter()
        .map(|l| {
            let acao: String = l.try_get("acao")?;
            Ok(Evento {
                arquivo: if acao == "baixou" { texto(l, "descricao")? } else { None },
                acao,
                por: texto(l, "usuario_nome")?.unwrap_or_else(|| "Sistema".into()),
                em: l.try_get("quando")?,
                mudou: mudancas(texto(l, "alteracoes")?, &contas),
            })
        })
        .collect()
    }

    pub async fn listas_da_receita(&self) -> sqlx::Result<Listas> {
        let pessoas = async |sql: &'static str| -> sqlx::Result<Vec<DaRevenda>> {
            sqlx::query(sql)
                .fetch_all(self.pool())
                .await?
                .iter()
                .map(|l| Ok(DaRevenda { id: l.try_get("id")?, nome: l.try_get("nome")?, revenda: l.try_get("revenda")?, conta: l.try_get("conta")? }))
                .collect()
        };
        Ok(Listas {
            revendas: pessoas("SELECT id, nome, CAST(NULL AS UNSIGNED) AS revenda, conta_financeira_id AS conta FROM revendas WHERE deleted_at IS NULL ORDER BY nome, id").await?,
            clientes: pessoas("SELECT id, nome, revenda_id AS revenda, CAST(NULL AS UNSIGNED) AS conta FROM clientes WHERE deleted_at IS NULL ORDER BY nome, id").await?,
            sistemas: sqlx::query("SELECT id, nome FROM sistemas WHERE natureza = 'produto' ORDER BY nome, id")
                .fetch_all(self.pool())
                .await?
                .iter()
                .map(|l| Ok(Nome { id: l.try_get("id")?, nome: l.try_get("nome")? }))
                .collect::<sqlx::Result<_>>()?,
        })
    }

    /// O arquivo, e a anotação de quem o levou: boleto e nota trazem conta bancária e CNPJ.
    pub async fn arquivo_da_receita(&self, id: Id) -> sqlx::Result<Option<(Id, String, String)>> {
        sqlx::query("SELECT cobranca_id, caminho, nome_original FROM cobranca_anexos WHERE id = ?")
            .bind(id)
            .fetch_optional(self.pool())
            .await?
            .map(|l| Ok((l.try_get("cobranca_id")?, l.try_get("caminho")?, l.try_get("nome_original")?)))
            .transpose()
    }
    pub async fn anotar_download_da_receita(&self, quem: &Quem, receita: Id, nome: &str) -> sqlx::Result<()> {
        let mut c = self.pool().acquire().await?;
        registro::anotar(&mut c, quem, &COBRANCA, receita, "baixou", nome, None).await
    }
}

/// O antes e o depois como gente lê.
fn mudancas(json: Option<String>, contas: &HashMap<String, String>) -> Vec<Mudou> {
    let Some(Value::Object(tudo)) = json.and_then(|j| serde_json::from_str(&j).ok()) else { return vec![] };
    tudo.into_iter()
        .filter_map(|(campo, par)| {
            let nome = match campo.as_str() {
                "descricao" => "Descrição",
                "valor" => "Valor",
                "data_vencimento" => "Vencimento",
                "data_pagamento" => "Recebida em",
                "valor_pago" => "Valor recebido",
                "status" => "Situação",
                "tipo" => "Tipo",
                "competencia" => "Mês de referência",
                "forma_pagamento" => "Forma de pagamento",
                "conta_financeira_id" => "Conta",
                "mp_status" => "Boleto",
                "mp_erro" => "Erro do boleto",
                // Números de outras tabelas e listas técnicas não dizem nada a quem lê.
                _ => return None,
            };
            let ler = |lado: &str| legivel(&campo, par.get(lado)?, contas);
            let (de, para) = (ler("de"), ler("para"));
            (de.is_some() || para.is_some()).then(|| Mudou { campo: nome.into(), de, para })
        })
        .collect()
}

fn legivel(campo: &str, valor: &Value, contas: &HashMap<String, String>) -> Option<String> {
    let cru = match valor {
        Value::Null => return None,
        Value::String(t) if t.trim().is_empty() => return None,
        Value::String(t) => t.clone(),
        outro => outro.to_string(),
    };
    Some(match campo {
        "valor" | "valor_pago" => cru.parse::<f64>().map_or(cru, |v| em_reais((v * 100.0).round() as i64)),
        "data_vencimento" | "data_pagamento" => {
            cru.get(..10).and_then(|d| d.parse::<NaiveDate>().ok()).map_or(cru, |d| d.format("%d/%m/%Y").to_string())
        }
        "competencia" => Mes::ler(&cru).map_or(cru, |m| m.comeco().format("%m/%Y").to_string()),
        "conta_financeira_id" => contas.get(&cru).cloned().unwrap_or_else(|| "conta removida".into()),
        "status" => nome_de(&cru, &[("pendente", "Em aberto"), ("pago", "Recebida"), ("cancelado", "Cancelada")]),
        "tipo" => nome_de(&cru, &TIPOS),
        "mp_status" => nome_de(
            &cru,
            &[
                ("pending", "Esperando pagamento"),
                ("in_process", "Em análise"),
                ("approved", "Pago"),
                ("cancelled", "Cancelado"),
                ("rejected", "Recusado"),
                ("refunded", "Devolvido"),
                ("charged_back", "Contestado"),
            ],
        ),
        _ => cru,
    })
}
fn nome_de(chave: &str, nomes: &[(&str, &str)]) -> String {
    nomes.iter().find(|n| n.0 == chave).map_or(chave, |n| n.1).to_owned()
}

const TIPOS: [(&str, &str); 4] =
    [("locacao_sistema", "Mensalidade de revenda"), ("locacao_cliente", "Mensalidade de cliente"), ("avulsa", "Avulsa"), ("direta", "Venda direta")];

// ---- o que se grava -------------------------------------------------------------------------

/// Os campos do formulário. Ao mudar, o que falta fica como está.
#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default)]
pub struct Dados {
    pub descricao: Option<String>,
    pub tipo: Option<String>,
    pub valor: Option<i64>,
    pub vencimento: Option<String>,
    #[serde(deserialize_with = "presente")]
    pub competencia: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    pub revenda: Option<Option<Id>>,
    #[serde(deserialize_with = "presente")]
    pub cliente: Option<Option<Id>>,
    #[serde(deserialize_with = "presente")]
    pub sistema: Option<Option<Id>>,
    #[serde(deserialize_with = "presente")]
    pub conta: Option<Option<Id>>,
    #[serde(deserialize_with = "presente")]
    pub forma: Option<Option<String>>,
}

#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default)]
pub struct Baixa {
    /// Sem ele, entrou o valor inteiro.
    pub valor: Option<i64>,
    /// Sem ela, foi hoje.
    pub data: Option<String>,
    pub conta: Option<Id>,
}
#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default)]
pub struct BaixaDeVarias {
    pub ids: Vec<Id>,
    pub data: Option<String>,
    /// Vale só para as que ainda não têm conta.
    pub conta: Option<Id>,
}

/// A receita trancada, como as regras precisam dela.
struct Trancada {
    descricao: String,
    status: String,
    valor: i64,
    conta: Option<Id>,
    valor_pago: Option<i64>,
    pago_em: Option<NaiveDate>,
    boleto: NoBanco,
}

/// Em que pé está o boleto do Mercado Pago, para o que se pode fazer com a receita.
#[derive(Clone, Copy, PartialEq)]
enum NoBanco {
    SemBoleto,
    /// Ainda pode ser pago. O PHP só confere boleto de mensalidade em aberto: fora disso, o pagamento chegaria sem ninguém saber.
    Vivo,
    Pago,
    /// Cancelado, recusado, devolvido ou contestado.
    Morto,
}

const SUMIU: Erro = Erro::NaoAchou("Esta receita não existe mais.");

impl Acao {
    async fn trancar_receita(&mut self, id: Id) -> Feito<Trancada> {
        let l = sqlx::query(
            "SELECT descricao, CAST(status AS CHAR) AS status, CAST(valor * 100 AS SIGNED) AS valor, conta_financeira_id,
                    CAST(valor_pago * 100 AS SIGNED) AS valor_pago, data_pagamento, mp_payment_id IS NOT NULL AS tem_boleto, mp_status
               FROM cobrancas WHERE id = ? FOR UPDATE",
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
            valor_pago: l.try_get("valor_pago")?,
            pago_em: l.try_get("data_pagamento")?,
            boleto: match (l.try_get::<i64, _>("tem_boleto")? != 0, texto(&l, "mp_status")?.as_deref()) {
                (_, Some("approved")) => NoBanco::Pago,
                (false, _) => NoBanco::SemBoleto,
                (_, Some("cancelled" | "rejected" | "refunded" | "charged_back")) => NoBanco::Morto,
                _ => NoBanco::Vivo,
            },
        })
    }

    /// Trancadas antes de qualquer leitura, e sempre na mesma ordem: duas baixas juntas esperam uma pela outra.
    async fn trancar_contas(&mut self, mut contas: Vec<Id>) -> Feito<()> {
        contas.sort_unstable();
        contas.dedup();
        for c in contas {
            sqlx::query("SELECT id FROM contas_financeiras WHERE id = ? FOR UPDATE").bind(c).execute(self.conexao()).await?;
        }
        Ok(())
    }

    /// Antes de cancelar ou remover: o dinheiro do boleto não pode ficar sem dono.
    fn sem_boleto_valendo(r: &Trancada) -> Feito<()> {
        match r.boleto {
            NoBanco::Vivo => regra("O boleto desta receita ainda pode ser pago. Cancele o boleto no Mercado Pago antes; em até uma hora a situação dele chega aqui."),
            NoBanco::Pago => regra("O boleto desta receita já foi pago. Escolha a conta em que entra: a baixa sai sozinha em até uma hora."),
            _ => Ok(()),
        }
    }

    /// As baixas antigas não guardaram de qual receita vieram: essas se reconhecem pelo que foi escrito.
    async fn entrada_da_receita(&mut self, id: Id, r: &Trancada) -> Feito<Option<Id>> {
        Ok(sqlx::query_scalar(
            "SELECT id FROM movimentacoes_financeiras
              WHERE conta_financeira_id = ? AND tipo = 'entrada'
                AND ((origem_type = ? AND origem_id = ?)
                     OR (origem_id IS NULL AND descricao = ? AND CAST(valor * 100 AS SIGNED) = ? AND data = ?))
              ORDER BY origem_id IS NULL, id DESC LIMIT 1 FOR UPDATE",
        )
        .bind(r.conta)
        .bind(DA_COBRANCA)
        .bind(id)
        .bind(&r.descricao)
        .bind(r.valor_pago)
        .bind(r.pago_em)
        .fetch_optional(self.conexao())
        .await?)
    }

    async fn confere(&mut self, sql: &'static str, id: Option<Id>, frase: &str) -> Feito<()> {
        let Some(id) = id else { return Ok(()) };
        let achou: Option<i64> = sqlx::query_scalar(sql).bind(id).fetch_optional(self.conexao()).await?;
        if achou.is_some() { Ok(()) } else { regra(frase) }
    }

    async fn colunas_da_receita(&mut self, d: Dados) -> Feito<Campos> {
        let mut campos: Campos = vec![];
        if let Some(r) = d.revenda {
            self.confere("SELECT 1 FROM revendas WHERE id = ? AND deleted_at IS NULL", r, "Esta revenda não existe mais.").await?;
            campos.push(("revenda_id", r.into()));
        }
        if let Some(c) = d.cliente {
            self.confere("SELECT 1 FROM clientes WHERE id = ? AND deleted_at IS NULL", c, "Este cliente não existe mais.").await?;
            campos.push(("cliente_id", c.into()));
        }
        if let Some(s) = d.sistema {
            self.confere("SELECT 1 FROM sistemas WHERE id = ?", s, "Este produto não existe mais.").await?;
            campos.push(("sistema_id", s.into()));
        }
        if let Some(c) = d.conta {
            self.confere("SELECT 1 FROM contas_financeiras WHERE id = ? AND ativo = 1", c, "Esta conta não está ativa. Escolha outra.").await?;
            campos.push(("conta_financeira_id", c.into()));
        }
        if let Some(t) = d.descricao {
            let Some(t) = ate(Some(t), 255, "Descrição")? else { return regra("Diga do que é esta receita.") };
            campos.push(("descricao", t.into()));
        }
        if let Some(v) = d.valor {
            if v <= 0 {
                return regra("Diga o valor.");
            }
            campos.push(("valor", dinheiro(Some(v))?));
        }
        if let Some(v) = d.vencimento {
            let Some(v) = dia(Some(v), "Vencimento")? else { return regra("Diga quando vence.") };
            campos.push(("data_vencimento", v.into()));
        }
        if let Some(t) = d.tipo {
            if !TIPOS.iter().any(|x| x.0 == t) {
                return regra("Escolha um tipo da lista.");
            }
            campos.push(("tipo", t.into()));
        }
        if let Some(c) = d.competencia {
            let c = ate(c, 7, "Mês de referência")?;
            if c.as_deref().is_some_and(|c| Mes::ler(c).is_none()) {
                return regra("Escolha um mês de referência válido.");
            }
            campos.push(("competencia", c.into()));
        }
        if let Some(f) = d.forma {
            campos.push(("forma_pagamento", ate(f, 255, "Forma de pagamento")?.into()));
        }
        Ok(campos)
    }

    pub async fn criar_receita(&mut self, d: Dados) -> Feito<Id> {
        for (falta, frase) in [
            (d.descricao.is_none(), "Diga do que é esta receita."),
            (d.valor.is_none(), "Diga o valor."),
            (d.vencimento.is_none(), "Diga quando vence."),
            (d.tipo.is_none(), "Escolha um tipo da lista."),
        ] {
            if falta {
                return regra(frase);
            }
        }
        let campos = self.colunas_da_receita(d).await?;
        let quem = self.quem.clone();
        Ok(registro::inserir(self.conexao(), &quem, &COBRANCA, campos).await?)
    }

    pub async fn mudar_receita(&mut self, id: Id, d: Dados) -> Feito<()> {
        let era = self.trancar_receita(id).await?;
        // O dinheiro já está no Caixa com aquele valor e naquela conta: mudar só aqui faria os dois discordarem.
        if era.status == "pago" && (d.valor.is_some_and(|v| v != era.valor) || d.conta.is_some_and(|c| c != era.conta)) {
            return regra("Esta receita já foi recebida. Para mudar o valor ou a conta, desfaça o recebimento antes.");
        }
        if era.status == "pendente" && matches!(era.boleto, NoBanco::Vivo | NoBanco::Pago) && d.tipo.as_deref().is_some_and(|t| t != "locacao_sistema") {
            return regra("Esta receita tem boleto, e só mensalidade de revenda tem o pagamento conferido. O tipo não pode mudar agora.");
        }
        // Com outro nome, a entrada antiga não seria mais achada na hora de desfazer.
        if era.status == "pago" && d.descricao.is_some() {
            self.trancar_contas(era.conta.into_iter().collect()).await?;
            if let Some(entrada) = self.entrada_da_receita(id, &era).await? {
                let origem = vec![("origem_type", DA_COBRANCA.into()), ("origem_id", id.into())];
                registro::regravar(self.conexao(), "movimentacoes_financeiras", entrada, origem).await?;
            }
        }
        let mesma_conta = d.conta == Some(era.conta);
        let campos = self.colunas_da_receita(Dados { conta: if mesma_conta { None } else { d.conta }, ..d }).await?;
        let quem = self.quem.clone();
        registro::alterar(self.conexao(), &quem, &COBRANCA, id, campos).await?;
        Ok(())
    }

    /// Entra no Caixa e sai do que está em aberto. As duas coisas ou nenhuma.
    pub async fn baixar_receita(&mut self, id: Id, b: Baixa) -> Feito<()> {
        let r = self.trancar_receita(id).await?;
        match r.status.as_str() {
            "pendente" => {}
            "pago" => return regra("Esta receita já foi recebida."),
            _ => return regra("Esta receita está cancelada. Reabra antes de receber."),
        }
        let hoje = registro::agora().date();
        let data = dia(b.data, "Data do recebimento")?.unwrap_or(hoje);
        if data > hoje {
            return regra("O dia do recebimento não pode ser depois de hoje.");
        }
        let valor = b.valor.unwrap_or(r.valor);
        if valor <= 0 {
            return regra("Diga quanto entrou.");
        }
        let Some(conta) = b.conta.or(r.conta) else { return regra("Escolha a conta em que o dinheiro entrou.") };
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
        registro::alterar(self.conexao(), &quem, &COBRANCA, id, campos).await?;
        let campos = vec![
            ("conta_financeira_id", conta.into()),
            ("tipo", "entrada".into()),
            ("descricao", r.descricao.into()),
            ("valor", dinheiro(Some(valor))?),
            ("saldo_resultante", "0.00".into()),
            ("data", data.into()),
            ("origem_type", DA_COBRANCA.into()),
            ("origem_id", id.into()),
        ];
        registro::inserir(self.conexao(), &quem, &MOVIMENTACAO, campos).await?;
        self.refazer_saldo(conta).await
    }

    /// Ou entram todas, ou nenhuma.
    pub async fn baixar_receitas(&mut self, b: BaixaDeVarias) -> Feito<usize> {
        let mut ids = b.ids;
        ids.sort_unstable();
        ids.dedup();
        if ids.is_empty() {
            return regra("Escolha ao menos uma receita.");
        }
        if ids.len() > 500 {
            return regra("Escolha até 500 receitas por vez.");
        }
        let mut contas = vec![];
        for &id in &ids {
            contas.extend(self.trancar_receita(id).await?.conta.or(b.conta));
        }
        self.trancar_contas(contas).await?;
        for &id in &ids {
            let r = self.trancar_receita(id).await?;
            if r.status != "pendente" {
                return regra(format!("«{}» não está mais em aberto. Confira a lista e marque de novo.", r.descricao));
            }
            let conta = if r.conta.is_none() { b.conta } else { None };
            self.baixar_receita(id, Baixa { valor: None, data: b.data.clone(), conta }).await?;
        }
        Ok(ids.len())
    }

    /// Volta a ficar em aberto, e a entrada sai do Caixa.
    pub async fn desfazer_recebimento(&mut self, id: Id) -> Feito<()> {
        let r = self.trancar_receita(id).await?;
        if r.status != "pago" {
            return regra("Esta receita não está recebida.");
        }
        if r.boleto == NoBanco::Pago {
            return regra("O boleto desta receita foi pago no Mercado Pago. O recebimento não pode ser desfeito aqui.");
        }
        let Some(conta) = r.conta else { return regra("Não achei no Caixa a entrada desta receita. Nada foi mudado.") };
        self.trancar_contas(vec![conta]).await?;
        let entrada = self.entrada_da_receita(id, &r).await?;
        let Some(entrada) = entrada else { return regra("Não achei no Caixa a entrada desta receita. Nada foi mudado.") };
        let quem = self.quem.clone();
        let campos = vec![("status", "pendente".into()), ("valor_pago", Valor::Nulo), ("data_pagamento", Valor::Nulo)];
        registro::alterar(self.conexao(), &quem, &COBRANCA, id, campos).await?;
        registro::excluir(self.conexao(), &quem, &MOVIMENTACAO, entrada).await?;
        self.refazer_saldo(conta).await
    }

    /// `true` cancela o que está em aberto; `false` reabre o que foi cancelado.
    pub async fn cancelar_receita(&mut self, id: Id, cancelar: bool) -> Feito<()> {
        let r = self.trancar_receita(id).await?;
        let (de, para) = if cancelar { ("pendente", "cancelado") } else { ("cancelado", "pendente") };
        if r.status != de {
            return regra(match (cancelar, r.status.as_str()) {
                (true, "pago") => "Esta receita já foi recebida. Desfaça o recebimento antes de cancelar.",
                (true, _) => "Esta receita já está cancelada.",
                _ => "Esta receita não está cancelada.",
            });
        }
        if cancelar {
            Self::sem_boleto_valendo(&r)?;
        }
        let quem = self.quem.clone();
        registro::alterar(self.conexao(), &quem, &COBRANCA, id, vec![("status", para.into())]).await?;
        Ok(())
    }

    /// Devolve os arquivos a apagar da pasta depois que a ação valer.
    pub async fn excluir_receita(&mut self, id: Id) -> Feito<Vec<String>> {
        let r = self.trancar_receita(id).await?;
        if r.status == "pago" {
            return regra("Esta receita já foi recebida, e a entrada está no Caixa. Desfaça o recebimento antes de remover.");
        }
        Self::sem_boleto_valendo(&r)?;
        let caminhos = sqlx::query_scalar("SELECT caminho FROM cobranca_anexos WHERE cobranca_id = ?").bind(id).fetch_all(self.conexao()).await?;
        let quem = self.quem.clone();
        registro::excluir(self.conexao(), &quem, &COBRANCA, id).await?;
        Ok(caminhos)
    }

    /// O saldo da conta é a soma do que passou por ela, na ordem das datas.
    async fn refazer_saldo(&mut self, conta: Id) -> Feito<()> {
        // Quem chama já trancou a conta, antes de ler qualquer coisa: a baixa que acabou de entrar por outra janela conta.
        let linhas = sqlx::query(
            "SELECT id, CAST(IF(tipo = 'saida', -valor, valor) * 100 AS SIGNED) AS valor, CAST(saldo_resultante * 100 AS SIGNED) AS saldo
               FROM movimentacoes_financeiras WHERE conta_financeira_id = ? ORDER BY data, id",
        )
        .bind(conta)
        .fetch_all(self.conexao())
        .await?;
        let mut saldo = 0i64;
        for l in &linhas {
            saldo += l.try_get::<i64, _>("valor")?;
            if l.try_get::<i64, _>("saldo")? != saldo {
                registro::regravar(self.conexao(), "movimentacoes_financeiras", l.try_get("id")?, vec![("saldo_resultante", com_sinal(saldo))]).await?;
            }
        }
        registro::regravar(self.conexao(), "contas_financeiras", conta, vec![("saldo", com_sinal(saldo))]).await?;
        Ok(())
    }

    pub async fn anexar_a_receita(&mut self, id: Id, tipo: &str, arquivos: &[ArquivoPronto]) -> Feito<()> {
        if !["nf", "boleto"].contains(&tipo) {
            return regra("Diga se é nota fiscal ou boleto.");
        }
        self.trancar_receita(id).await?;
        let quem = self.quem.clone();
        for a in arquivos {
            let campos = vec![
                ("tipo", tipo.into()),
                ("nome_original", a.nome_original.clone().into()),
                ("nome_arquivo", a.nome_arquivo.clone().into()),
                ("caminho", a.caminho.clone().into()),
                ("tamanho", (a.tamanho as i64).into()),
                ("cobranca_id", id.into()),
            ];
            registro::inserir(self.conexao(), &quem, &COBRANCA_ANEXO, campos).await?;
        }
        Ok(())
    }

    pub async fn excluir_anexo_da_receita(&mut self, id: Id) -> Feito<Vec<String>> {
        let caminho: String = sqlx::query_scalar("SELECT caminho FROM cobranca_anexos WHERE id = ? FOR UPDATE")
            .bind(id)
            .fetch_optional(self.conexao())
            .await?
            .ok_or(Erro::NaoAchou("Este anexo não existe mais."))?;
        let quem = self.quem.clone();
        registro::excluir(self.conexao(), &quem, &COBRANCA_ANEXO, id).await?;
        Ok(vec![caminho])
    }
}

/// O Caixa pode estar no vermelho.
fn com_sinal(centavos: i64) -> Valor {
    let sinal = if centavos < 0 { "-" } else { "" };
    let v = centavos.unsigned_abs();
    format!("{sinal}{}.{:02}", v / 100, v % 100).into()
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn o_periodo_do_endereco() {
        let d = |t: &str| t.parse::<NaiveDate>().unwrap();
        let p = |mes: &str, de: &str, ate: &str| Quando { mes: mes.into(), de: de.into(), ate: ate.into() }.periodo(d("2026-12-31"));
        let vale = |a: &str, b: &str| Periodo { de: Some(d(a)), ate: Some(d(b)) };
        assert_eq!(p("", "", ""), vale("2026-12-01", "2026-12-31"));
        assert_eq!(p("2027-02", "", ""), vale("2027-02-01", "2027-02-28"));
        assert_eq!(p("torto", "2026-99-01", "x"), vale("2026-12-01", "2026-12-31"));
        // Trocadas, as pontas se arrumam.
        assert_eq!(p("", "2026-11-20", "2026-11-03"), vale("2026-11-03", "2026-11-20"));
        assert_eq!(p("todos", "", ""), Periodo { de: None, ate: None });
    }

    #[test]
    fn o_saldo_pode_ser_negativo() {
        assert_eq!(com_sinal(-5), Valor::Texto("-0.05".into()));
        assert_eq!(com_sinal(-515_444), Valor::Texto("-5154.44".into()));
        assert_eq!(com_sinal(0), Valor::Texto("0.00".into()));
    }

    #[test]
    fn o_historico_como_gente_le() {
        let contas = HashMap::from([("1".to_owned(), "Banco".to_owned())]);
        let m = mudancas(
            Some(r#"{"valor":{"de":"10.50","para":"1200.00"},"status":{"de":"pendente","para":"pago"},"conta_financeira_id":{"de":null,"para":1},"data_pagamento":{"de":null,"para":"2026-12-29 00:00:00"},"detalhamento":{"de":null,"para":"[]"},"mp_status":{"de":"pending","para":"novidade"}}"#.into()),
            &contas,
        );
        let ver = |c: &str| m.iter().find(|x| x.campo == c).map(|x| (x.de.clone().unwrap_or_default(), x.para.clone().unwrap_or_default())).unwrap();
        assert_eq!(ver("Valor"), ("R$ 10,50".into(), "R$ 1.200,00".into()));
        assert_eq!(ver("Situação"), ("Em aberto".into(), "Recebida".into()));
        assert_eq!(ver("Conta"), ("".into(), "Banco".into()));
        assert_eq!(ver("Recebida em").1, "29/12/2026");
        assert_eq!(ver("Boleto").1, "novidade");
        assert_eq!(m.len(), 5);
        assert!(mudancas(Some("lixo".into()), &contas).is_empty());
    }
}
