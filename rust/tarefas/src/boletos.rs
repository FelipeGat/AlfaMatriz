//! Cobrança de revendas: quem paga por cliente, quanto, e o boleto que sai disso.
//! Espelha `CobrancaRevendasController` e `BoletoDaRevenda`. As rotinas continuam no PHP: a das 8h emite e a de
//! hora em hora confere. As duas partes trancam a cobrança e usam a mesma chave, e o boleto nunca sai em dobro.
//!
//! Diferente do PHP: boleto cancelado ou recusado dá lugar a outro, com vencimento novo; o dinheiro de uma
//! cobrança que já estava recebida ou cancelada vira aviso; tirar um cliente da conta fica na auditoria; conta do Caixa
//! desativada conta como falta; e conferir com sucesso apaga o erro da tentativa anterior.

use std::collections::HashMap;

use chrono::{DateTime, Days, NaiveDate, NaiveDateTime};
use chrono_tz::America::Sao_Paulo;
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};
use sqlx::Row;

use crate::acoes::{Acao, Aviso, Erro, Feito, ate, dia, presente, regra};
use crate::banco::{Banco, instante, texto};
use crate::clientes::{DadosDaRevenda, formal};
use crate::documento;
use crate::dominio::{Id, Instante};
use crate::faturamento::{self, Fora, Mes, Situacao, em_reais};
use crate::funil::{dinheiro, parece_email};
use crate::mercadopago::{MercadoPago, numero};
use crate::produtos::{Preco, preco_so_dela, precos_por_sistema};
use crate::receitas::{Baixa, Conta};
use crate::registro::{self, CLIENTE, COBRANCA, Campos, PRECO, REVENDA};

/// Os limites do boleto no Mercado Pago.
const MINIMO: i64 = 300;
pub const DIAS: u64 = 28;
/// O nome do preço que esta tela grava. É por ele que o PHP também o acha.
const POR_CLIENTE: &str = "Por cliente";
const ULTIMAS: u32 = 12;

// ---- o que a tela lê ------------------------------------------------------------------------

/// Um cliente da revenda num produto, e se ele entra na conta.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Cliente {
    pub id: Id,
    pub nome: String,
    pub cobra: bool,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Produto {
    pub sistema: Id,
    pub nome: String,
    pub slug: String,
    pub marca: Option<i64>,
    /// Quanto ela paga por cliente, em centavos.
    pub preco: Option<i64>,
    /// O preço dela é de outro tipo, feito em Produtos: aqui não se muda.
    pub outro_preco: Option<String>,
    pub quantos: i64,
    pub valor: i64,
    /// Já entrou num fechamento deste mês.
    pub fechado: bool,
    pub clientes: Vec<Cliente>,
}

/// O fechamento que vem aí. Sai no último dia do mês, e o boleto na manhã seguinte.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Proximo {
    pub competencia: String,
    pub vencimento: NaiveDate,
    pub sai_em: NaiveDate,
    pub total: i64,
}

#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Boleto {
    /// A palavra do Mercado Pago.
    pub status: Option<String>,
    pub detalhe: Option<String>,
    pub url: Option<String>,
    pub linha: Option<String>,
    pub emitido_em: Option<Instante>,
    pub conferido_em: Option<Instante>,
}

/// O que dá para emitir agora.
#[derive(Debug, Clone, Copy, PartialEq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Emitir {
    /// Com o vencimento que a cobrança já tem.
    Agora,
    /// O boleto antigo não vale mais, ou o vencimento passou: pede outro dia.
    ComOutroDia,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Cobranca {
    pub id: Id,
    pub descricao: String,
    pub competencia: Option<String>,
    pub valor: i64,
    /// "pendente", "pago" ou "cancelado".
    pub status: String,
    pub vencimento: NaiveDate,
    pub pago_em: Option<NaiveDate>,
    pub valor_pago: Option<i64>,
    pub boleto: Option<Boleto>,
    /// Por que a última tentativa não deu certo.
    pub erro: Option<String>,
    pub emitir: Option<Emitir>,
    /// Por que não dá para emitir, quando não dá e se esperava que desse.
    pub impedimento: Option<String>,
}

#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Revenda {
    pub id: Id,
    pub nome: String,
    pub por_cliente: bool,
    pub dia: Option<u32>,
    pub cnpj: Option<String>,
    pub email: Option<String>,
    pub cep: Option<String>,
    pub logradouro: Option<String>,
    pub numero: Option<String>,
    pub bairro: Option<String>,
    pub cidade: Option<String>,
    pub uf: Option<String>,
    pub conta: Option<Id>,
    /// Desativada, ela não recebe a baixa: conta como falta.
    #[serde(skip)]
    pub conta_vale: bool,
    /// Os campos que faltam para o boleto sair, pelo nome deles aqui.
    pub falta: Vec<&'static str>,
    pub proximo: Option<Proximo>,
    pub produtos: Vec<Produto>,
    /// As últimas, e toda a que ainda se espera receber.
    pub cobrancas: Vec<Cobranca>,
}

#[derive(Debug, Serialize)]
pub struct Boletos {
    /// Muda quando qualquer cobrança, preço, cliente ou dado de boleto muda.
    pub marca: String,
    pub hoje: NaiveDate,
    /// O servidor tem a credencial do Mercado Pago.
    pub configurado: bool,
    /// Só as ativas; quem paga por cliente vem antes.
    pub revendas: Vec<Revenda>,
    pub contas: Vec<Conta>,
}

const NOMES: [(&str, &str); 7] = [
    ("cnpj", "CNPJ"),
    ("email", "e-mail"),
    ("cep", "CEP"),
    ("logradouro", "rua"),
    ("cidade", "cidade"),
    ("uf", "UF"),
    ("conta", "conta do Caixa"),
];

fn so_numeros(t: Option<&str>) -> String {
    t.unwrap_or_default().chars().filter(char::is_ascii_digit).collect()
}

impl Revenda {
    fn da_linha(l: &sqlx::mysql::MySqlRow) -> sqlx::Result<Self> {
        let mut r = Revenda {
            id: l.try_get("id")?,
            nome: l.try_get("nome")?,
            por_cliente: l.try_get("cobranca_por_cliente")?,
            dia: l.try_get::<Option<u64>, _>("dia")?.map(|d| d as u32),
            cnpj: texto(l, "cnpj")?,
            email: texto(l, "email_financeiro")?,
            cep: texto(l, "cep")?,
            logradouro: texto(l, "logradouro")?,
            numero: texto(l, "numero")?,
            bairro: texto(l, "bairro")?,
            cidade: texto(l, "cidade")?,
            uf: texto(l, "uf")?,
            conta: l.try_get("conta_financeira_id")?,
            conta_vale: l.try_get("conta_vale")?,
            ..Revenda::default()
        };
        r.falta = r.faltando();
        Ok(r)
    }

    /// `Revenda::faltaParaBoleto`.
    pub(crate) fn faltando(&self) -> Vec<&'static str> {
        let tem = |t: &Option<String>| t.as_deref().is_some_and(|t| !t.trim().is_empty());
        let certos = [
            self.cnpj.as_deref().and_then(documento::limpo).is_some_and(|c| c.len() == 14),
            self.email.as_deref().is_some_and(parece_email),
            so_numeros(self.cep.as_deref()).len() == 8,
            tem(&self.logradouro),
            tem(&self.cidade),
            self.uf.as_deref().is_some_and(|u| u.len() == 2 && u.bytes().all(|b| b.is_ascii_uppercase())),
            self.conta.is_some() && self.conta_vale,
        ];
        NOMES.iter().zip(certos).filter(|(_, certo)| !certo).map(|(n, _)| n.0).collect()
    }
}

const DA_REVENDA: &str = "id, nome, cobranca_por_cliente, CAST(dia_vencimento AS UNSIGNED) AS dia, cnpj, email_financeiro, cep, logradouro, numero, bairro,
    cidade, uf, conta_financeira_id, EXISTS (SELECT 1 FROM contas_financeiras f WHERE f.id = revendas.conta_financeira_id AND f.ativo = 1) AS conta_vale";

/// O boleto que o cliente não consegue mais pagar, e nunca foi pago.
fn morto(status: Option<&str>) -> bool {
    matches!(status, Some("cancelled" | "rejected"))
}

/// Por que esta cobrança não pode ter boleto agora, fora o vencimento.
fn impedimento(configurado: bool, valor: i64, r: Option<&Revenda>) -> Option<String> {
    let Some(r) = r.filter(|r| r.por_cliente) else { return Some("A revenda não paga por cliente: o boleto não sai por aqui.".into()) };
    if !configurado {
        return Some("O Mercado Pago não está configurado neste servidor.".into());
    }
    if valor < MINIMO {
        return Some("O boleto do Mercado Pago começa em R$ 3,00.".into());
    }
    if r.falta.is_empty() {
        return None;
    }
    let nomes: Vec<&str> = NOMES.iter().filter(|n| r.falta.contains(&n.0)).map(|n| n.1).collect();
    Some(format!("Falta nos dados do boleto: {}.", nomes.join(", ")))
}

/// `boleto` é o status do que ela tem, se tiver.
pub(crate) fn o_que_emitir(status: &str, valor: i64, vencimento: NaiveDate, boleto: Option<Option<&str>>, configurado: bool, r: Option<&Revenda>, hoje: NaiveDate) -> (Option<Emitir>, Option<String>) {
    if status == "pendente" && matches!(boleto, Some(Some("refunded" | "charged_back"))) {
        return (None, Some("O boleto foi pago e o dinheiro voltou. Para cobrar de novo, cancele esta em Receitas e lance outra igual.".into()));
    }
    if status != "pendente" || boleto.is_some_and(|b| !morto(b)) {
        return (None, None);
    }
    if let Some(frase) = impedimento(configurado, valor, r) {
        return (None, Some(frase));
    }
    if boleto.is_some() || vencimento <= hoje {
        return (Some(Emitir::ComOutroDia), None);
    }
    if vencimento > hoje + Days::new(DIAS) {
        return (None, Some(format!("O boleto do Mercado Pago vence em até {DIAS} dias: ele sai sozinho, mais perto do vencimento.")));
    }
    (Some(Emitir::Agora), None)
}

impl Banco {
    /// `faturamento` é a marca do Faturamento: dela saem os clientes, os preços e a conta.
    pub async fn marca_dos_boletos(&self, faturamento: &str) -> sqlx::Result<String> {
        let daqui: String = sqlx::query_scalar(
            "SELECT CONCAT_WS('-',
               (SELECT COALESCE(SUM(CRC32(JSON_ARRAY(id, descricao, valor_pago, conta_financeira_id, mp_payment_id, mp_status, mp_status_detail, mp_ticket_url,
                   mp_linha_digitavel, mp_emitido_em, mp_conferido_em, mp_erro))), 0) FROM cobrancas WHERE tipo = 'locacao_sistema'),
               (SELECT COALESCE(SUM(CRC32(JSON_ARRAY(id, cnpj, email_financeiro, cep, logradouro, numero, bairro, cidade, uf, conta_financeira_id))), 0)
                  FROM revendas WHERE deleted_at IS NULL),
               (SELECT COALESCE(SUM(CRC32(JSON_ARRAY(id, nome, ativo))), 0) FROM contas_financeiras))",
        )
        .fetch_one(self.pool())
        .await?;
        Ok(format!("{daqui}_{faturamento}"))
    }

    pub async fn boletos(&self, mp: &MercadoPago) -> sqlx::Result<Boletos> {
        // Antes de ler: mudança que chegar no meio deixa a marca velha, e a tela lê de novo.
        let marca = self.marca_dos_boletos(&self.marca_do_faturamento().await?).await?;
        let hoje = registro::agora().date();
        let mut c = self.pool().acquire().await?;
        let sql = format!("SELECT {DA_REVENDA} FROM revendas WHERE ativo = 1 AND deleted_at IS NULL ORDER BY cobranca_por_cliente DESC, nome, id");
        let mut revendas = sqlx::query(sqlx::AssertSqlSafe(sql)).fetch_all(&mut *c).await?.iter().map(Revenda::da_linha).collect::<sqlx::Result<Vec<_>>>()?;
        let lugar: HashMap<Id, usize> = revendas.iter().enumerate().map(|(i, r)| (r.id, i)).collect();

        let precos = precos_por_sistema(&mut c, hoje).await?;
        for (mes, conta) in faturamento::proximas_por_cliente(&mut c, hoje).await? {
            let Some(r) = conta.id.and_then(|id| lugar.get(&id)).map(|&i| &mut revendas[i]) else { continue };
            r.proximo = Some(Proximo { competencia: mes.chave(), vencimento: conta.vencimento, sai_em: mes.proximo().comeco(), total: conta.total });
            for l in conta.linhas {
                let Some(sistema) = l.sistema else { continue };
                let preco = precos.get(&sistema).and_then(|p| preco_so_dela(p, r.id));
                r.produtos.push(Produto {
                    sistema,
                    marca: self.icone(&l.slug),
                    preco: preco.filter(|p| simples(p)).and_then(|p| p.excedente),
                    outro_preco: preco.filter(|p| !simples(p)).map(|p| p.nome.clone()),
                    quantos: l.quantos,
                    valor: l.valor,
                    fechado: l.situacao == Situacao::JaFechada,
                    clientes: l.clientes.into_iter().filter_map(|c| Some(Cliente { id: c.id?, nome: c.nome, cobra: c.fora != Some(Fora::NaoCobrado) })).collect(),
                    nome: l.nome,
                    slug: l.slug,
                });
            }
        }

        for l in sqlx::query(
            "SELECT * FROM (SELECT id, revenda_id, descricao, competencia, CAST(valor * 100 AS SIGNED) AS valor, CAST(status AS CHAR) AS status, data_vencimento,
                    data_pagamento, CAST(valor_pago * 100 AS SIGNED) AS valor_pago, mp_payment_id IS NOT NULL AS tem_boleto, mp_status, mp_status_detail, mp_ticket_url,
                    mp_linha_digitavel, CAST(mp_emitido_em AS DATETIME) AS emitido, CAST(mp_conferido_em AS DATETIME) AS conferido, mp_erro,
                    ROW_NUMBER() OVER (PARTITION BY revenda_id ORDER BY data_vencimento DESC, id DESC) AS n
               FROM cobrancas WHERE tipo = 'locacao_sistema' AND revenda_id IS NOT NULL) x
              WHERE n <= ? OR status = 'pendente' ORDER BY data_vencimento DESC, id DESC",
        )
        .bind(ULTIMAS)
        .fetch_all(&mut *c)
        .await?
        {
            let Some(&i) = lugar.get(&l.try_get::<Id, _>("revenda_id")?) else { continue };
            let hora = |coluna: &str| -> sqlx::Result<Option<Instante>> { Ok(l.try_get::<Option<NaiveDateTime>, _>(coluna)?.map(instante)) };
            let boleto = if l.try_get::<i64, _>("tem_boleto")? != 0 {
                Some(Boleto {
                    status: texto(&l, "mp_status")?,
                    detalhe: texto(&l, "mp_status_detail")?,
                    url: texto(&l, "mp_ticket_url")?.filter(|u| u.starts_with("https://")),
                    linha: texto(&l, "mp_linha_digitavel")?,
                    emitido_em: hora("emitido")?,
                    conferido_em: hora("conferido")?,
                })
            } else {
                None
            };
            let (status, valor, vencimento): (String, i64, NaiveDate) = (l.try_get("status")?, l.try_get("valor")?, l.try_get("data_vencimento")?);
            let (emitir, impedimento) = o_que_emitir(&status, valor, vencimento, boleto.as_ref().map(|b| b.status.as_deref()), mp.configurado(), Some(&revendas[i]), hoje);
            revendas[i].cobrancas.push(Cobranca {
                id: l.try_get("id")?,
                descricao: l.try_get("descricao")?,
                competencia: texto(&l, "competencia")?,
                valor,
                status,
                vencimento,
                pago_em: l.try_get("data_pagamento")?,
                valor_pago: l.try_get("valor_pago")?,
                boleto,
                erro: sem_o_da_rotina(texto(&l, "mp_erro")?),
                emitir,
                impedimento,
            });
        }

        let contas = sqlx::query("SELECT id, nome, ativo FROM contas_financeiras ORDER BY nome, id")
            .fetch_all(&mut *c)
            .await?
            .iter()
            .map(|l| Ok(Conta { id: l.try_get("id")?, nome: l.try_get("nome")?, ativa: l.try_get("ativo")? }))
            .collect::<sqlx::Result<_>>()?;
        Ok(Boletos { marca, hoje, configurado: mp.configurado(), revendas, contas })
    }
}

/// Como começam as frases de `BoletoDaRevenda::impedimento`.
const DA_ROTINA: [&str; 7] = ["Valor abaixo do mínimo", "A revenda não está na cobrança", "Falta na revenda", "Esta cobrança já tem boleto", "O vencimento já passou", "O boleto do Mercado Pago vence em até", "O Mercado Pago não está configurado"];

/// A rotina das 8h grava como erro o que faltava naquela hora. Isso a tela já diz, e com os dados de agora.
pub(crate) fn sem_o_da_rotina(erro: Option<String>) -> Option<String> {
    erro.filter(|e| !DA_ROTINA.iter().any(|x| e.starts_with(x)))
}

/// Como começa o aviso do boleto que saiu com outro valor ou outro dia. Fica na cobrança enquanto ele valer.
const DIFERENTE: &str = "O boleto saiu de ";

/// Um valor por cliente e mais nada.
fn simples(p: &Preco) -> bool {
    p.base == 0 && p.inclusas.unwrap_or(0) == 0 && p.limite.is_none() && p.excedente.is_some()
}

// ---- o que se grava -------------------------------------------------------------------------

/// Os dados do boleto. O que falta fica como está.
#[derive(Default, Deserialize)]
#[serde(default)]
pub struct Dados {
    pub por_cliente: Option<bool>,
    #[serde(deserialize_with = "presente")]
    pub dia: Option<Option<i64>>,
    #[serde(deserialize_with = "presente")]
    pub cnpj: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    pub email: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    pub cep: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    pub logradouro: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    pub numero: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    pub bairro: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    pub cidade: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    pub uf: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    pub conta: Option<Option<Id>>,
}

/// O que a pessoa viu e confirmou. O vencimento é o novo, quando o da cobrança não serve mais.
#[derive(Debug, Default, Deserialize)]
#[serde(default)]
pub struct Emissao {
    pub vencimento: Option<String>,
    pub valor: Option<i64>,
}

/// O que aconteceu lá fora. Nos dois casos há o que gravar: quem chamou confirma antes de responder.
pub type NoBanco = Result<String, String>;

/// A cobrança trancada, como o boleto precisa dela.
struct Trancada {
    id: Id,
    descricao: String,
    tipo: String,
    status: String,
    valor: i64,
    vencimento: NaiveDate,
    conta: Option<Id>,
    revenda: Option<Revenda>,
    boleto: Option<String>,
    mp_status: Option<String>,
    erro: Option<String>,
}

impl Trancada {
    fn de_quem(&self) -> &str {
        self.revenda.as_ref().map_or("Revenda removida", |r| &r.nome)
    }
    fn aviso(&self, grave: bool, icone: &'static str, titulo: &str, meta: String) -> Aviso {
        Aviso::do_boleto(self.revenda.as_ref().map(|r| r.id), grave, icone, format!("{titulo}: {}", self.de_quem()), meta)
    }

    fn pedido(&self, r: &Revenda, vencimento: NaiveDate) -> Value {
        let nome = r.nome.trim();
        let (primeiro, resto) = nome.split_once(' ').unwrap_or((nome, nome));
        let escrito = |t: &Option<String>, senao: &str| t.clone().filter(|t| !t.is_empty()).unwrap_or_else(|| senao.into());
        json!({
            // Centavos inteiros sobre cem: sai com duas casas, sem sobra.
            "transaction_amount": self.valor as f64 / 100.0,
            "description": self.descricao.chars().take(250).collect::<String>(),
            "payment_method_id": "bolbradesco",
            "date_of_expiration": format!("{vencimento}T23:59:59.000-03:00"),
            "external_reference": format!("MATRIZ-COBRANCA-{}", self.id),
            "payer": {
                "email": r.email,
                "first_name": primeiro,
                "last_name": if resto.is_empty() { primeiro } else { resto },
                "identification": { "type": "CNPJ", "number": r.cnpj.as_deref().and_then(documento::limpo) },
                "address": {
                    "zip_code": so_numeros(r.cep.as_deref()),
                    "street_name": r.logradouro,
                    "street_number": escrito(&r.numero, "S/N"),
                    "neighborhood": escrito(&r.bairro, "Centro"),
                    "city": r.cidade,
                    "federal_unit": r.uf,
                },
            },
        })
    }
}

fn corta(v: &Value, limite: usize) -> Option<String> {
    v.as_str().filter(|t| !t.is_empty()).map(|t| t.chars().take(limite).collect())
}
/// O dia, em São Paulo, de uma hora que o Mercado Pago mandou.
fn dia_de(v: &Value) -> Option<NaiveDate> {
    DateTime::parse_from_rfc3339(v.as_str()?).ok().map(|d| d.with_timezone(&Sao_Paulo).date_naive())
}
fn centavos(v: &Value) -> Option<i64> {
    v.as_f64().or_else(|| v.as_str()?.parse().ok()).map(|v| (v * 100.0).round() as i64).filter(|&v| v > 0)
}
fn falado(status: &str) -> &str {
    match status {
        "pending" => "esperando pagamento",
        "in_process" => "em análise",
        "approved" => "pago",
        "cancelled" => "cancelado",
        "rejected" => "recusado",
        "refunded" => "devolvido",
        "charged_back" => "contestado",
        outro => outro,
    }
}

const SUMIU: Erro = Erro::NaoAchou("Esta cobrança não existe mais.");

impl Acao {
    pub async fn mudar_cobranca_da_revenda(&mut self, id: Id, d: Dados) -> Feito<()> {
        self.trancar_revenda(id).await?;
        let mut campos = self.colunas_da_revenda(DadosDaRevenda::so_o_cnpj(d.cnpj), Some(id)).await?;
        if let Some(v) = d.por_cliente {
            campos.push(("cobranca_por_cliente", v.into()));
        }
        if let Some(v) = d.dia {
            if v.is_some_and(|v| !(1..=28).contains(&v)) {
                return regra("O dia do vencimento vai de 1 a 28.");
            }
            campos.push(("dia_vencimento", v.into()));
        }
        if let Some(v) = d.email {
            campos.push(("email_financeiro", formal(v, 190, "E-mail")?.into()));
        }
        for (coluna, valor, limite, nome) in [
            ("cep", d.cep, 9, "CEP"),
            ("logradouro", d.logradouro, 190, "Rua"),
            ("numero", d.numero, 20, "Número"),
            ("bairro", d.bairro, 120, "Bairro"),
            ("cidade", d.cidade, 120, "Cidade"),
        ] {
            if let Some(v) = valor {
                campos.push((coluna, ate(v, limite, nome)?.into()));
            }
        }
        if let Some(v) = d.uf {
            let v = ate(v, 2, "UF")?.map(|u| u.to_uppercase());
            if v.as_deref().is_some_and(|u| u.len() != 2 || !u.bytes().all(|b| b.is_ascii_uppercase())) {
                return regra("A UF são duas letras, como TO.");
            }
            campos.push(("uf", v.into()));
        }
        if let Some(v) = d.conta {
            self.confere("SELECT 1 FROM contas_financeiras WHERE id = ? AND ativo = 1", v, "Esta conta não está ativa. Escolha outra.").await?;
            campos.push(("conta_financeira_id", v.into()));
        }
        let quem = self.quem.clone();
        registro::alterar(self.conexao(), &quem, &REVENDA, id, campos).await?;
        Ok(())
    }

    /// Quanto esta revenda paga por cliente neste produto. Vale desde o começo do mês: é o que o fechamento cobra.
    pub async fn preco_por_cliente(&mut self, revenda: Id, sistema: Id, valor: i64) -> Feito<()> {
        if !(0..=9_999_900).contains(&valor) {
            return regra("O preço por cliente vai até R$ 99.999.");
        }
        self.trancar_revenda(revenda).await?;
        self.confere("SELECT 1 FROM sistemas WHERE id = ? AND natureza = 'produto'", Some(sistema), "Este produto não existe mais.").await?;
        let hoje = self.agora.date();
        let campos: Campos = vec![
            ("preco_base", "0.00".into()),
            ("unidades_inclusas", 0i64.into()),
            ("valor_excedente_unidade", dinheiro(Some(valor))?),
            ("limite_unidades", None::<i64>.into()),
            ("ordem", 0i64.into()),
            ("vigencia_inicio", Mes::de(hoje).comeco().into()),
            ("vigencia_fim", None::<NaiveDate>.into()),
        ];
        let quem = self.quem.clone();
        let tem: Option<Id> = sqlx::query_scalar("SELECT id FROM precos_atacado WHERE sistema_id = ? AND revenda_id = ? AND nome = ? ORDER BY id LIMIT 1 FOR UPDATE")
            .bind(sistema)
            .bind(revenda)
            .bind(POR_CLIENTE)
            .fetch_optional(self.conexao())
            .await?;
        let id = match tem {
            Some(id) => {
                registro::alterar(self.conexao(), &quem, &PRECO, id, campos).await?;
                id
            }
            None => {
                let dono: Campos = vec![("sistema_id", sistema.into()), ("revenda_id", revenda.into()), ("nome", POR_CLIENTE.into())];
                registro::inserir(self.conexao(), &quem, &PRECO, dono.into_iter().chain(campos).collect()).await?
            }
        };
        // Outro preço só dela na frente ganharia deste, e a tela mostraria um valor que ninguém cobra.
        let precos = precos_por_sistema(self.conexao(), hoje).await?;
        match precos.get(&sistema).and_then(|p| preco_so_dela(p, revenda)) {
            Some(p) if p.id == id => Ok(()),
            outro => regra(format!("Esta revenda tem outro preço neste produto, «{}», que vale antes. Mude em Produtos.", outro.map_or("sem nome", |p| &p.nome))),
        }
    }

    /// Põe ou tira um cliente da conta da revenda. O uso dele não muda.
    pub async fn cobrar_cliente(&mut self, revenda: Id, cliente: Id, sistema: Id, cobra: bool) -> Feito<()> {
        self.trancar_revenda(revenda).await?;
        let l: Option<(String, String, bool)> = sqlx::query_as(
            "SELECT c.nome, s.nome, v.faturavel FROM cliente_sistema v JOIN clientes c ON c.id = v.cliente_id JOIN sistemas s ON s.id = v.sistema_id
              WHERE v.cliente_id = ? AND v.sistema_id = ? AND c.revenda_id = ? AND c.deleted_at IS NULL FOR UPDATE",
        )
        .bind(cliente)
        .bind(sistema)
        .bind(revenda)
        .fetch_optional(self.conexao())
        .await?;
        let Some((nome, produto, era)) = l else { return Err(Erro::NaoAchou("Este cliente não usa mais este produto.")) };
        if era == cobra {
            return Ok(());
        }
        sqlx::query("UPDATE cliente_sistema SET faturavel = ?, updated_at = ? WHERE cliente_id = ? AND sistema_id = ?")
            .bind(cobra)
            .bind(self.agora)
            .bind(cliente)
            .bind(sistema)
            .execute(self.conexao())
            .await?;
        let como = |sim: bool| format!("{produto}: {}", if sim { "cobrado" } else { "não cobrado" });
        let mudou = Map::from_iter([("faturavel".to_owned(), json!({ "de": como(era), "para": como(cobra) }))]);
        let quem = self.quem.clone();
        registro::anotar(self.conexao(), &quem, &CLIENTE, cliente, "alterou", &nome, Some(mudou)).await?;
        Ok(())
    }

    // ---- o boleto -------------------------------------------------------------------------

    /// Trancada: a rotina e o botão, ou dois cliques, esperam aqui, e o segundo acha o boleto do primeiro.
    async fn trancar_para_boleto(&mut self, id: Id) -> Feito<Trancada> {
        let l = sqlx::query(
            "SELECT descricao, CAST(tipo AS CHAR) AS tipo, CAST(status AS CHAR) AS status, CAST(valor * 100 AS SIGNED) AS valor, data_vencimento, conta_financeira_id,
                    revenda_id, mp_payment_id, mp_status, mp_erro FROM cobrancas WHERE id = ? FOR UPDATE",
        )
        .bind(id)
        .fetch_optional(self.conexao())
        .await?
        .ok_or(SUMIU)?;
        let sql = format!("SELECT {DA_REVENDA} FROM revendas WHERE id = ? AND deleted_at IS NULL");
        let revenda = sqlx::query(sqlx::AssertSqlSafe(sql))
            .bind(l.try_get::<Option<Id>, _>("revenda_id")?)
            .fetch_optional(self.conexao())
            .await?
            .map(|r| Revenda::da_linha(&r))
            .transpose()?;
        Ok(Trancada {
            id,
            descricao: l.try_get("descricao")?,
            tipo: l.try_get("tipo")?,
            status: l.try_get("status")?,
            valor: l.try_get("valor")?,
            vencimento: l.try_get("data_vencimento")?,
            conta: l.try_get("conta_financeira_id")?,
            revenda,
            boleto: texto(&l, "mp_payment_id")?,
            mp_status: texto(&l, "mp_status")?,
            erro: texto(&l, "mp_erro")?,
        })
    }

    pub async fn emitir_boleto(&mut self, id: Id, visto: Emissao, mp: &MercadoPago) -> Feito<NoBanco> {
        let mut c = self.trancar_para_boleto(id).await?;
        if c.tipo != "locacao_sistema" || c.status != "pendente" {
            return regra("Só mensalidade de revenda em aberto tem boleto.");
        }
        let hoje = self.agora.date();
        let novo = dia(visto.vencimento, "Vencimento")?;
        let boleto = c.boleto.as_ref().map(|_| c.mp_status.as_deref());
        let (como, impedido) = o_que_emitir(&c.status, c.valor, c.vencimento, boleto, mp.configurado(), c.revenda.as_ref(), hoje);
        if let Some(frase) = impedido {
            return regra(frase);
        }
        if visto.valor.is_some_and(|v| v != c.valor) || (como == Some(Emitir::Agora) && novo.is_some_and(|d| d != c.vencimento)) {
            return regra(format!("A cobrança mudou: agora são {}, com vencimento em {}. Feche esta janela, confira e emita de novo.", em_reais(c.valor), c.vencimento.format("%d/%m/%Y")));
        }
        let vence = match como {
            None => return regra("Esta cobrança já tem boleto."),
            Some(Emitir::Agora) => c.vencimento,
            Some(Emitir::ComOutroDia) => match novo {
                None => return regra("Escolha o novo vencimento."),
                Some(d) if d <= hoje || d > hoje + Days::new(DIAS) => return regra(format!("O vencimento vai de amanhã até {}.", (hoje + Days::new(DIAS)).format("%d/%m"))),
                Some(d) => d,
            },
        };
        let mut chave = format!("matriz-cobranca-{id}");
        if let Some(antigo) = c.boleto.clone() {
            // O que está gravado pode ter até uma hora. Pagar dois boletos da mesma cobrança seria pior que esperar.
            let p = match mp.consultar(&antigo).await {
                Ok(p) => p,
                Err(e) => return self.falhou(id, format!("Não consegui conferir o boleto antigo, e não emiti outro. {e}")).await,
            };
            let status = p["status"].as_str().unwrap_or_default().to_owned();
            if !morto(Some(&status)) {
                let frase = self.gravar_consulta(&c, &p).await?;
                return Ok(Err(format!("Não emiti outro: o boleto antigo está {}. {}", falado(&status), frase.unwrap_or_else(|e| e))));
            }
            chave = format!("{chave}-depois-de-{antigo}");
        }
        let Some(revenda) = c.revenda.take() else { return Err(SUMIU) };
        let p = match mp.emitir(&c.pedido(&revenda, vence), &chave).await {
            Ok(p) => p,
            Err(e) => return self.falhou(id, e).await,
        };
        c.revenda = Some(revenda);
        // A mesma chave traz de volta o boleto que já tinha saído, e o vencimento é o dele.
        let pedido = (c.valor, vence);
        let vence = dia_de(&p["date_of_expiration"]).unwrap_or(vence);
        let feito = (centavos(&p["transaction_amount"]).unwrap_or(c.valor), vence);
        // Ou saiu numa tentativa que não chegou a ser gravada, e a cobrança mudou depois, ou o banco mudou o dia.
        let diferente = (feito != pedido).then(|| format!("{DIFERENTE}{}, com vencimento em {}, diferente do pedido. Se não serve, cancele-o no Mercado Pago e emita outro.", em_reais(feito.0), feito.1.format("%d/%m/%Y")));
        let status = corta(&p["status"], 30);
        let t = &p["transaction_details"];
        let campos: Campos = vec![
            ("data_vencimento", vence.into()),
            ("mp_payment_id", numero(&p).into()),
            ("mp_status", status.clone().into()),
            ("mp_status_detail", corta(&p["status_detail"], 60).into()),
            ("mp_ticket_url", corta(&t["external_resource_url"], 500).filter(|u| u.starts_with("https://")).into()),
            ("mp_linha_digitavel", corta(&t["digitable_line"], 100).into()),
            ("mp_codigo_barras", corta(&p["barcode"]["content"], 100).into()),
            ("mp_emitido_em", self.agora.into()),
            ("mp_erro", diferente.clone().filter(|_| !morto(status.as_deref())).into()),
            ("forma_pagamento", "boleto".into()),
        ];
        let quem = self.quem.clone();
        registro::alterar(self.conexao(), &quem, &COBRANCA, id, campos).await?;
        eprintln!("boletos: cobrança {id} emitida, pagamento {}", numero(&p).unwrap_or_default());
        if morto(status.as_deref()) {
            let como = falado(status.as_deref().unwrap_or_default());
            self.avisar_dos_boletos(&c.aviso(true, "alert-triangle", &format!("Boleto {como}"), format!("{} · o banco não aceitou o boleto", em_reais(c.valor)))).await?;
            return Ok(Err(format!("O Mercado Pago fez o boleto, mas ele já voltou {como}. Confira os dados da revenda e tente outro.")));
        }
        if let Some(frase) = diferente {
            let como = format!("{}, com vencimento em {}", em_reais(feito.0), feito.1.format("%d/%m/%Y"));
            self.avisar_dos_boletos(&c.aviso(true, "alert-triangle", "Boleto diferente da cobrança", como.clone())).await?;
            return Ok(Err(frase));
        }
        self.avisar_dos_boletos(&c.aviso(false, "banknotes", "Boleto emitido", format!("{} · vence {}", em_reais(c.valor), vence.format("%d/%m")))).await?;
        Ok(Ok(format!("Boleto de {} emitido: vence em {}.", em_reais(c.valor), vence.format("%d/%m/%Y"))))
    }

    async fn falhou(&mut self, id: Id, frase: String) -> Feito<NoBanco> {
        let quem = self.quem.clone();
        let erro: String = frase.chars().take(255).collect();
        registro::alterar(self.conexao(), &quem, &COBRANCA, id, vec![("mp_erro", erro.into())]).await?;
        Ok(Err(frase))
    }

    /// Pergunta ao Mercado Pago agora, sem esperar a próxima hora. Pago, dá a baixa.
    pub async fn conferir_boleto(&mut self, id: Id, mp: &MercadoPago) -> Feito<NoBanco> {
        let c = self.trancar_para_boleto(id).await?;
        let Some(boleto) = c.boleto.as_deref().filter(|_| c.tipo == "locacao_sistema") else { return regra("Esta cobrança ainda não tem boleto.") };
        match mp.consultar(boleto).await {
            Ok(p) => self.gravar_consulta(&c, &p).await,
            Err(e) => Ok(Err(e)),
        }
    }

    async fn gravar_consulta(&mut self, c: &Trancada, p: &Value) -> Feito<NoBanco> {
        let status = corta(&p["status"], 30).unwrap_or_else(|| "desconhecido".into());
        let quem = self.quem.clone();
        let erro = c.erro.clone().filter(|e| e.starts_with(DIFERENTE) && !morto(Some(&status)));
        let campos: Campos = vec![("mp_status", status.clone().into()), ("mp_status_detail", corta(&p["status_detail"], 60).into()), ("mp_conferido_em", self.agora.into()), ("mp_erro", erro.into())];
        registro::alterar(self.conexao(), &quem, &COBRANCA, c.id, campos).await?;
        let novidade = c.mp_status.as_deref() != Some(&status);
        if status != "approved" {
            if novidade && matches!(status.as_str(), "cancelled" | "rejected" | "refunded" | "charged_back") {
                self.avisar_dos_boletos(&c.aviso(true, "alert-triangle", &format!("Boleto {}", falado(&status)), format!("{} · {}", em_reais(c.valor), c.descricao))).await?;
            }
            return Ok(Ok(match status.as_str() {
                "pending" => "Ainda não foi pago.".into(),
                outro => format!("O boleto está {}.", falado(outro)),
            }));
        }
        let hoje = self.agora.date();
        let t = &p["transaction_details"];
        let valor = centavos(&t["total_paid_amount"]).or_else(|| centavos(&p["transaction_amount"])).unwrap_or(c.valor);
        let data = dia_de(&p["date_approved"]).unwrap_or(hoje).min(hoje);
        let quanto = format!("{} em {}", em_reais(valor), data.format("%d/%m"));
        if c.status != "pendente" {
            if !novidade {
                return Ok(Ok("O boleto está pago, e isso já estava registrado.".into()));
            }
            let (como, frase) = if c.status == "pago" {
                ("já estava recebida", "O boleto foi pago, e esta cobrança já estava como recebida. Confira se o dinheiro não entrou duas vezes.")
            } else {
                ("está cancelada", "O boleto foi pago, e esta cobrança está cancelada. Reabra em Receitas e confira de novo para dar a baixa.")
            };
            self.avisar_dos_boletos(&c.aviso(true, "alert-triangle", "Boleto pago, mas a cobrança não estava aberta", format!("{quanto} · {como}"))).await?;
            return Ok(Err(frase.into()));
        }
        let conta = match c.conta {
            Some(conta) => Some(conta),
            None => {
                sqlx::query_scalar("SELECT id FROM contas_financeiras WHERE id = ? AND ativo = 1")
                    .bind(c.revenda.as_ref().and_then(|r| r.conta))
                    .fetch_optional(self.conexao())
                    .await?
            }
        };
        let Some(conta) = conta else {
            if novidade {
                self.avisar_dos_boletos(&c.aviso(true, "alert-triangle", "Boleto pago, mas sem baixa", format!("{quanto} · falta a conta do Caixa"))).await?;
            }
            return Ok(Err("O boleto foi pago, mas falta a conta do Caixa. Escolha a conta nos dados do boleto e confira de novo.".into()));
        };
        self.baixar_receita(c.id, Baixa { valor: Some(valor), data: Some(data.to_string()), conta: Some(conta) }).await?;
        eprintln!("boletos: cobrança {} paga e baixada", c.id);
        self.avisar_dos_boletos(&c.aviso(false, "check-circle", "Boleto pago", format!("{quanto} · baixa feita no Caixa"))).await?;
        Ok(Ok(format!("Pago: {quanto}. A baixa foi feita no Caixa.")))
    }

    /// Quem vê a Cobrança de revendas.
    async fn avisar_dos_boletos(&mut self, a: &Aviso) -> sqlx::Result<()> {
        let ids: Vec<Id> = sqlx::query_scalar(
            "SELECT DISTINCT u.id FROM users u
               JOIN perfil_user pu ON pu.user_id = u.id
               JOIN perfil_permissao pp ON pp.perfil_id = pu.perfil_id AND pp.ler = 1
               JOIN permissoes p ON p.id = pp.permissao_id AND p.recurso = 'cobranca_revendas'
              WHERE u.ativo = 1 AND u.revenda_id IS NULL AND u.deleted_at IS NULL ORDER BY u.id",
        )
        .fetch_all(self.conexao())
        .await?;
        for id in ids {
            self.avisar(Some(id), a).await?;
        }
        Ok(())
    }
}

#[cfg(test)]
mod testes {
    use super::*;

    fn completa() -> Revenda {
        let s = |t: &str| Some(t.to_owned());
        Revenda {
            id: 1,
            nome: "Parceria Norte Ltda".into(),
            por_cliente: true,
            cnpj: s("11.222.333/0001-81"),
            email: s("a@b.com"),
            cep: s("77000-000"),
            logradouro: s("Rua A"),
            cidade: s("Palmas"),
            uf: s("TO"),
            conta: Some(1),
            conta_vale: true,
            ..Revenda::default()
        }
    }
    fn d(t: &str) -> NaiveDate {
        t.parse().unwrap()
    }

    #[test]
    fn o_que_falta_para_o_boleto() {
        assert!(completa().faltando().is_empty());
        assert_eq!(Revenda::default().faltando(), ["cnpj", "email", "cep", "logradouro", "cidade", "uf", "conta"]);
        let torta = Revenda { cnpj: Some("123.456.789-00".into()), uf: Some("to".into()), cidade: Some("  ".into()), ..completa() };
        assert_eq!(torta.faltando(), ["cnpj", "cidade", "uf"]);
        for (cnpj, falta) in [("12.abc.345/01de-35", false), ("12ABC34501DE35", false), ("12.ABC.345/01DE-36", true)] {
            assert_eq!(!Revenda { cnpj: Some(cnpj.into()), ..completa() }.faltando().is_empty(), falta, "{cnpj}");
        }
    }

    #[test]
    fn quando_se_pode_emitir() {
        let hoje = d("2026-12-29");
        let r = completa();
        let ver = |status: &str, valor, vence: &str, boleto, r: &Revenda| {
            let (e, i) = o_que_emitir(status, valor, d(vence), boleto, true, Some(r), hoje);
            (e, i.is_some())
        };
        assert_eq!(ver("pendente", 300, "2026-12-30", None, &r), (Some(Emitir::Agora), false));
        assert_eq!(ver("pendente", 299, "2026-12-30", None, &r), (None, true));
        assert_eq!(ver("pendente", 300, "2026-12-29", None, &r), (Some(Emitir::ComOutroDia), false));
        assert_eq!(ver("pendente", 300, "2027-01-26", None, &r), (Some(Emitir::Agora), false));
        assert_eq!(ver("pendente", 300, "2027-01-27", None, &r), (None, true));
        for morto in ["cancelled", "rejected"] {
            assert_eq!(ver("pendente", 300, "2027-01-10", Some(Some(morto)), &r), (Some(Emitir::ComOutroDia), false));
        }
        // Vivo, pago, contestado ou sem notícia: não sai outro.
        for vivo in [Some("pending"), Some("in_process"), Some("approved"), Some("novidade"), None] {
            assert_eq!(ver("pendente", 300, "2026-12-01", Some(vivo), &r), (None, false));
        }
        for voltou in ["refunded", "charged_back"] {
            assert_eq!(ver("pendente", 300, "2027-01-10", Some(Some(voltou)), &r), (None, true));
        }
        for fechada in ["pago", "cancelado"] {
            assert_eq!(ver(fechada, 300, "2026-12-30", None, &r), (None, false));
        }
        assert_eq!(ver("pendente", 300, "2026-12-30", None, &Revenda { por_cliente: false, ..completa() }), (None, true));
        assert_eq!(ver("pendente", 300, "2026-12-30", None, &Revenda { falta: vec!["cep"], ..completa() }), (None, true));
        assert_eq!(o_que_emitir("pendente", 300, d("2026-12-30"), None, false, Some(&r), hoje).0, None);
    }

    #[test]
    fn o_dia_e_o_de_sao_paulo() {
        // O Mercado Pago responde em -04:00: onze da noite lá já é meia-noite aqui.
        assert_eq!(dia_de(&json!("2026-12-11T22:59:59.000-04:00")), Some(d("2026-12-11")));
        assert_eq!(dia_de(&json!("2026-12-11T23:30:00.000-04:00")), Some(d("2026-12-12")));
        assert_eq!(dia_de(&json!("torto")), None);
        assert_eq!((centavos(&json!(1538.30)), centavos(&json!("12.5")), centavos(&json!(0)), centavos(&Value::Null)), (Some(153_830), Some(1250), None, None));
    }
}
