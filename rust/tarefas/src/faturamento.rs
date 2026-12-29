//! Faturamento: o que cada revenda paga à Alfa no mês, e a cobrança que sai disso.
//! Espelha `FaturamentoController` e `FaturamentoService::gerarParaCompetencia`. O fechamento automático do
//! último dia do mês continua no PHP, e o boleto lê o que está gravado aqui: as linhas têm de sair iguais.
//!
//! Há uma conta só, `calcular`. A tela em PHP tinha duas, e a prévia contava quem a cobrança deixava de fora.

use std::collections::{BTreeMap, HashMap, HashSet};

use chrono::{Datelike, Days, Months, NaiveDate};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};
use sqlx::{MySqlConnection, Row};

use crate::acoes::{Acao, Aviso, Feito, regra};
use crate::banco::{Banco, texto};
use crate::dominio::Id;
use crate::funil::dinheiro;
use crate::produtos::{Preco, preco_de, preco_so_dela, precos_por_sistema};
use crate::registro::{self, COBRANCA, Campos};

/// Quantos meses já cobrados a tela oferece.
const MESES: u32 = 24;

/// O mês que se cobra, guardado pelo primeiro dia dele.
#[derive(Debug, Clone, Copy, PartialEq, Eq, PartialOrd, Ord)]
pub struct Mes(NaiveDate);

impl Mes {
    pub fn de(dia: NaiveDate) -> Self {
        Mes(dia.with_day(1).unwrap_or(dia))
    }
    /// "2026-12". Fora de um século razoável é endereço torto.
    pub fn ler(chave: &str) -> Option<Self> {
        let (ano, mes) = chave.split_once('-').filter(|(a, m)| a.len() == 4 && m.len() == 2)?;
        let ano = ano.parse().ok().filter(|a| (2020..2100).contains(a))?;
        NaiveDate::from_ymd_opt(ano, mes.parse().ok()?, 1).map(Mes)
    }
    pub fn chave(self) -> String {
        self.0.format("%Y-%m").to_string()
    }
    pub fn comeco(self) -> NaiveDate {
        self.0
    }
    fn seguinte(self) -> NaiveDate {
        self.0 + Months::new(1)
    }
    pub fn proximo(self) -> Self {
        Mes(self.seguinte())
    }
    pub fn fim(self) -> NaiveDate {
        self.seguinte().pred_opt().unwrap_or(self.0)
    }
    /// O dia que a revenda escolheu, no mês seguinte. Sem ele, cinco dias depois do fim do mês.
    pub fn vencimento(self, dia: Option<u32>) -> NaiveDate {
        let ultimo = (self.seguinte() + Months::new(1)).pred_opt().map_or(28, |d| d.day());
        dia.filter(|&d| d > 0)
            .and_then(|d| self.seguinte().with_day(d.min(ultimo)))
            .unwrap_or_else(|| self.fim() + Days::new(5))
    }
}

// ---- o que a tela lê ------------------------------------------------------------------------

/// Por que um cliente que usa o produto não entra na conta da revenda.
#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Fora {
    /// Marcado como cortesia ou teste em Cobrança de revendas.
    NaoCobrado,
    /// Tem contrato com a Alfa e recebe a cobrança dele.
    Contrato,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Cliente {
    /// Vazio no que já foi cobrado: lá ficou guardado só o nome.
    pub id: Option<Id>,
    pub nome: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub fora: Option<Fora>,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Modulo {
    pub codigo: String,
    pub nome: String,
    pub clientes: i64,
    pub valor: i64,
}

#[derive(Debug, Clone, Copy, Default, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Situacao {
    #[default]
    Cobra,
    /// Nenhum preço atende esta quantidade: a revenda usa e não paga.
    SemPreco,
    /// Usa, mas todos os clientes ficam de fora.
    SemCliente,
    /// Já fechado neste mês, e a cobrança não existe mais.
    JaFechada,
}

/// Um produto na conta de uma revenda. Dinheiro sempre em centavos.
#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Linha {
    /// Vazio quando o produto do que já foi cobrado não existe mais com aquele nome.
    pub sistema: Option<Id>,
    pub nome: String,
    pub slug: String,
    pub marca: Option<i64>,
    pub unidade: Option<String>,
    pub situacao: Situacao,
    /// Quantos entram na conta.
    pub quantos: i64,
    pub clientes: Vec<Cliente>,
    pub preco: Option<String>,
    /// A conta por extenso: "12 × R$ 33,33".
    pub calculo: Option<String>,
    pub licenca: i64,
    pub modulos: Vec<Modulo>,
    pub valor_modulos: i64,
    pub valor: i64,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Cobranca {
    pub id: Id,
    pub valor: i64,
    /// "pendente", "pago" ou "cancelado".
    pub status: String,
    pub vencimento: NaiveDate,
    pub pago_em: Option<NaiveDate>,
    pub criada_em: Option<NaiveDate>,
    pub boleto: bool,
}

/// O que um produto custou na cobrança e o que custaria agora.
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Mudou {
    pub nome: String,
    pub clientes: (i64, i64),
    pub valor: (i64, i64),
}
#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Hoje {
    pub total: i64,
    pub mudou: Vec<Mudou>,
}

#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Revenda {
    /// Vazio quando a revenda da cobrança foi apagada.
    pub id: Option<Id>,
    pub nome: String,
    /// Paga um valor por cliente, e o boleto dela sai sozinho.
    pub por_cliente: bool,
    pub vencimento: NaiveDate,
    /// Cobrada, são as linhas da cobrança. Sem cobrança, a conta de agora.
    pub linhas: Vec<Linha>,
    pub total: i64,
    pub cobranca: Option<Cobranca>,
    /// Só no que já foi cobrado, e só quando a conta de agora dá outro valor.
    pub hoje: Option<Hoje>,
}

#[derive(Debug, Clone, PartialEq, Serialize)]
pub struct Cobrado {
    pub competencia: String,
    pub valor: i64,
    pub cobrancas: i64,
}

#[derive(Debug, Serialize)]
pub struct Ciclo {
    /// Muda quando qualquer cliente, preço, contrato ou cobrança muda.
    pub marca: String,
    pub competencia: String,
    /// O mês de hoje.
    pub atual: String,
    pub revendas: Vec<Revenda>,
    /// As ativas que não usam produto nenhum.
    pub sem_clientes: Vec<String>,
    pub meses: Vec<Cobrado>,
}

/// "R$ 1.234,56".
pub fn em_reais(centavos: i64) -> String {
    format!("R$ {},{:02}", milhar(centavos / 100), centavos % 100)
}
/// Os centavos só aparecem quando existem.
fn reais(centavos: i64) -> String {
    let t = em_reais(centavos);
    t.strip_suffix(",00").map_or(t.clone(), str::to_owned)
}
fn milhar(n: i64) -> String {
    let d = n.to_string();
    let mut t = String::new();
    for (i, c) in d.chars().enumerate() {
        if i > 0 && (d.len() - i).is_multiple_of(3) {
            t.push('.');
        }
        t.push(c);
    }
    t
}

/// A conta por extenso: é ela que deixa conferir o valor.
fn por_extenso(p: &Preco, unidades: i64) -> String {
    let inclusas = p.inclusas.unwrap_or(0);
    match p.excedente {
        None => format!("{} fechado{}", reais(p.base), p.limite.map_or(String::new(), |l| format!(", até {}", milhar(l)))),
        Some(v) if p.base == 0 && inclusas == 0 => format!("{} × {}", milhar(unidades), reais(v)),
        Some(v) if unidades > inclusas => format!("{} + {} × {}", reais(p.base), milhar(unidades - inclusas), reais(v)),
        Some(_) => format!("{}, com {} no preço", reais(p.base), milhar(inclusas)),
    }
}

/// Um produto como a conta precisa dele.
struct Produto {
    id: Id,
    nome: String,
    slug: String,
    unidade: Option<String>,
}

struct Uso {
    cliente: Id,
    nome: String,
    faturavel: bool,
    contrato: bool,
}

struct Contratado {
    cliente: Id,
    codigo: String,
    nome: String,
    valor: i64,
}

fn linha(p: &Produto, precos: &[Preco], revenda: Id, por_cliente: bool, usos: &[Uso], modulos: &[Contratado]) -> Linha {
    let clientes: Vec<Cliente> = usos
        .iter()
        .map(|u| Cliente {
            id: Some(u.cliente),
            nome: u.nome.clone(),
            // Quem paga por cliente paga por todos os que são cobrados, tenham contrato ou não. Nas outras,
            // quem tem contrato já recebe a cobrança dele, e contar de novo cobraria duas vezes.
            fora: match por_cliente {
                true if !u.faturavel => Some(Fora::NaoCobrado),
                false if u.contrato => Some(Fora::Contrato),
                _ => None,
            },
        })
        .collect();
    let contam: HashSet<Id> = clientes.iter().filter(|c| c.fora.is_none()).filter_map(|c| c.id).collect();
    let quantos = contam.len() as i64;
    let mut l = Linha {
        sistema: Some(p.id),
        nome: p.nome.clone(),
        slug: p.slug.clone(),
        unidade: p.unidade.clone(),
        quantos,
        clientes,
        ..Linha::default()
    };
    if quantos == 0 {
        l.situacao = Situacao::SemCliente;
        return l;
    }
    // Por cliente, só vale o preço dela: as faixas gerais ganhariam por serem mais baratas no volume.
    let preco = if por_cliente { preco_so_dela(precos, revenda) } else { preco_de(precos, Some(revenda), quantos) };
    let Some(preco) = preco else {
        l.situacao = Situacao::SemPreco;
        return l;
    };
    l.licenca = preco.mensalidade(quantos);
    l.preco = Some(preco.nome.clone());
    // O preço por cliente já é o valor cheio: módulo não soma.
    let mut por_codigo: BTreeMap<&str, Modulo> = BTreeMap::new();
    for m in modulos.iter().filter(|m| !por_cliente && contam.contains(&m.cliente)) {
        let x = por_codigo
            .entry(&m.codigo)
            .or_insert_with(|| Modulo { codigo: m.codigo.clone(), nome: m.nome.clone(), clientes: 0, valor: 0 });
        x.clientes += 1;
        x.valor += m.valor;
    }
    l.modulos = por_codigo.into_values().collect();
    l.valor_modulos = l.modulos.iter().map(|m| m.valor).sum();
    l.valor = l.licenca + l.valor_modulos;
    let modulos = if l.valor_modulos > 0 { format!(" + módulos {}", reais(l.valor_modulos)) } else { String::new() };
    l.calculo = Some(por_extenso(preco, quantos) + &modulos);
    l
}

impl Revenda {
    /// O produto já fechado no mês não se cobra de novo, mesmo que a cobrança dele tenha sido apagada.
    fn fechar(&mut self, fechadas: &HashSet<(Id, Id)>) {
        for l in &mut self.linhas {
            if self.id.zip(l.sistema).is_some_and(|par| fechadas.contains(&par)) {
                *l = Linha {
                    situacao: Situacao::JaFechada,
                    preco: None,
                    calculo: None,
                    licenca: 0,
                    modulos: vec![],
                    valor_modulos: 0,
                    valor: 0,
                    ..std::mem::take(l)
                };
            }
        }
        self.total = self.linhas.iter().map(|l| l.valor).sum();
    }
}

/// Os pares de revenda e produto que já entraram num fechamento deste mês.
async fn fechadas(c: &mut MySqlConnection, mes: Mes) -> sqlx::Result<HashSet<(Id, Id)>> {
    Ok(sqlx::query_as("SELECT revenda_id, sistema_id FROM faturamento_snapshot WHERE competencia = ?")
        .bind(mes.chave())
        .fetch_all(c)
        .await?
        .into_iter()
        .collect())
}

/// O que cada revenda ativa paga neste mês, com os clientes e os preços de agora.
/// Na conexão de quem pede: ao gerar, é a mesma que trancou as revendas.
async fn calcular(c: &mut MySqlConnection, mes: Mes) -> sqlx::Result<Vec<Revenda>> {
    contar(c, mes, false).await
}

/// `supor`: a conta de todas como se pagassem por cliente.
async fn contar(c: &mut MySqlConnection, mes: Mes, supor: bool) -> sqlx::Result<Vec<Revenda>> {
    let hoje = registro::agora().date();
    let produtos: Vec<Produto> =
        sqlx::query("SELECT id, nome, slug, unidade_cobranca FROM sistemas WHERE natureza = 'produto' AND ativo = 1 ORDER BY nome, id")
            .fetch_all(&mut *c)
            .await?
            .iter()
            .map(|l| Ok(Produto { id: l.try_get("id")?, nome: l.try_get("nome")?, slug: l.try_get("slug")?, unidade: texto(l, "unidade_cobranca")? }))
            .collect::<sqlx::Result<_>>()?;
    let precos = precos_por_sistema(&mut *c, hoje).await?;

    let mut usos: HashMap<(Id, Id), Vec<Uso>> = HashMap::new();
    for l in sqlx::query(
        "SELECT v.sistema_id, c.revenda_id, c.id, c.nome, v.faturavel,
                EXISTS (SELECT 1 FROM cliente_contratos k WHERE k.cliente_id = c.id AND k.sistema_id = v.sistema_id AND k.status = 'ativo') AS contrato
           FROM cliente_sistema v JOIN clientes c ON c.id = v.cliente_id
          WHERE v.ativo = 1 AND c.ativo = 1 AND c.deleted_at IS NULL AND c.revenda_id IS NOT NULL ORDER BY c.nome, c.id",
    )
    .fetch_all(&mut *c)
    .await?
    {
        usos.entry((l.try_get("revenda_id")?, l.try_get("sistema_id")?)).or_default().push(Uso {
            cliente: l.try_get("id")?,
            nome: l.try_get("nome")?,
            faturavel: l.try_get("faturavel")?,
            contrato: l.try_get::<i64, _>("contrato")? != 0,
        });
    }

    let mut modulos: HashMap<Id, Vec<Contratado>> = HashMap::new();
    for l in sqlx::query(
        "SELECT d.sistema_id, m.cliente_id, d.codigo, d.nome, CAST(COALESCE(m.valor_mensal, 0) * 100 AS SIGNED) AS valor
           FROM cliente_modulo m JOIN modulos d ON d.id = m.modulo_id
          WHERE m.status = 'ativo' AND (m.data_inicio IS NULL OR m.data_inicio <= ?) AND (m.data_fim IS NULL OR m.data_fim >= ?)",
    )
    .bind(mes.fim())
    .bind(mes.0)
    .fetch_all(&mut *c)
    .await?
    {
        modulos.entry(l.try_get("sistema_id")?).or_default().push(Contratado {
            cliente: l.try_get("cliente_id")?,
            codigo: l.try_get("codigo")?,
            nome: l.try_get("nome")?,
            valor: l.try_get("valor")?,
        });
    }

    sqlx::query(
        "SELECT id, nome, cobranca_por_cliente, CAST(dia_vencimento AS UNSIGNED) AS dia FROM revendas
          WHERE ativo = 1 AND deleted_at IS NULL ORDER BY nome, id",
    )
    .fetch_all(&mut *c)
    .await?
    .iter()
    .map(|l| {
        let id: Id = l.try_get("id")?;
        let por_cliente = l.try_get("cobranca_por_cliente")?;
        let linhas: Vec<Linha> = produtos
            .iter()
            .filter_map(|p| {
                let usos = usos.get(&(id, p.id))?;
                let vazio = (vec![], vec![]);
                let precos = precos.get(&p.id).unwrap_or(&vazio.0);
                Some(linha(p, precos, id, por_cliente || supor, usos, modulos.get(&p.id).unwrap_or(&vazio.1)))
            })
            .collect();
        Ok(Revenda {
            id: Some(id),
            nome: l.try_get("nome")?,
            por_cliente,
            vencimento: mes.vencimento(l.try_get::<Option<u64>, _>("dia")?.map(|d| d as u32)),
            total: linhas.iter().map(|l| l.valor).sum(),
            linhas,
            cobranca: None,
            hoje: None,
        })
    })
    .collect()
}

/// Quem ainda vai ser cobrado neste mês: a revenda, quando vence e quanto.
pub(crate) async fn por_cobrar(c: &mut MySqlConnection, mes: Mes) -> sqlx::Result<Vec<(Id, String, NaiveDate, i64)>> {
    let mut contas = calcular(&mut *c, mes).await?;
    let fechadas = fechadas(&mut *c, mes).await?;
    let cobradas: Vec<Id> = cobradas(c, mes).await?;
    contas.iter_mut().for_each(|r| r.fechar(&fechadas));
    Ok(contas.into_iter().filter(|r| r.total > 0).filter_map(|r| Some((r.id.filter(|id| !cobradas.contains(id))?, r.nome, r.vencimento, r.total))).collect())
}

/// O próximo fechamento de cada revenda, por cliente: o deste mês, ou o do outro se este já foi cobrado.
/// Quem ainda não paga por cliente vem com a conta que daria.
pub(crate) async fn proximas_por_cliente(c: &mut MySqlConnection, hoje: NaiveDate) -> sqlx::Result<Vec<(Mes, Revenda)>> {
    let atual = Mes::de(hoje);
    let cobradas = cobradas(&mut *c, atual).await?;
    let mut saida = vec![];
    for mes in [atual, atual.proximo()] {
        let fechadas = fechadas(&mut *c, mes).await?;
        for mut r in contar(&mut *c, mes, true).await? {
            if r.id.is_some_and(|id| cobradas.contains(&id) == (mes != atual)) {
                r.fechar(&fechadas);
                saida.push((mes, r));
            }
        }
    }
    Ok(saida)
}

/// As revendas que já têm a cobrança deste mês, mesmo cancelada.
async fn cobradas(c: &mut MySqlConnection, mes: Mes) -> sqlx::Result<Vec<Id>> {
    sqlx::query_scalar("SELECT revenda_id FROM cobrancas WHERE tipo = 'locacao_sistema' AND competencia = ? AND revenda_id IS NOT NULL")
        .bind(mes.chave())
        .fetch_all(c)
        .await
}

/// O que ficou escrito dentro da cobrança quando ela saiu. Cobrança lançada à mão não tem nada.
pub(crate) fn do_detalhamento(json: Option<String>, conhecidos: &HashMap<String, (Id, String, Option<String>)>) -> Vec<Linha> {
    let Some(Value::Array(itens)) = json.and_then(|j| serde_json::from_str(&j).ok()) else { return vec![] };
    let centavos = |v: &Value| (v.as_f64().or_else(|| v.as_str()?.parse().ok()).unwrap_or(0.0) * 100.0).round() as i64;
    let escrito = |v: &Value| v.as_str().map(str::to_owned);
    itens
        .iter()
        .filter_map(|i| {
            let nome = escrito(&i["sistema"])?;
            let conhecido = conhecidos.get(&nome);
            let valor = centavos(&i["valor"]);
            let valor_modulos = centavos(&i["valor_modulos"]);
            Some(Linha {
                sistema: conhecido.map(|s| s.0),
                slug: conhecido.map(|s| s.1.clone()).unwrap_or_default(),
                unidade: conhecido.and_then(|s| s.2.clone()),
                nome,
                quantos: i["clientes_ativos"].as_i64().unwrap_or(0),
                clientes: i["clientes"]
                    .as_array()
                    .into_iter()
                    .flatten()
                    .filter_map(|c| Some(Cliente { id: None, nome: escrito(c)?, fora: None }))
                    .collect(),
                preco: escrito(&i["tier"]),
                licenca: if i["valor_licenciamento"].is_null() { valor - valor_modulos } else { centavos(&i["valor_licenciamento"]) },
                modulos: i["modulos"]
                    .as_array()
                    .into_iter()
                    .flatten()
                    .map(|m| Modulo {
                        codigo: escrito(&m["codigo"]).unwrap_or_default(),
                        nome: escrito(&m["nome"]).unwrap_or_default(),
                        clientes: m["clientes"].as_i64().unwrap_or(0),
                        valor: centavos(&m["valor"]),
                    })
                    .collect(),
                valor_modulos,
                valor,
                ..Linha::default()
            })
        })
        .collect()
}

/// O que mudou, produto a produto, entre a cobrança e a conta de agora.
fn comparar(cobradas: &[Linha], agora: &[Linha], valor: i64) -> Option<Hoje> {
    let total: i64 = agora.iter().map(|l| l.valor).sum();
    if total == valor {
        return None;
    }
    let nomes: std::collections::BTreeSet<&str> = cobradas.iter().chain(agora).map(|l| l.nome.as_str()).collect();
    let de = |lista: &[Linha], nome: &str| lista.iter().find(|l| l.nome == nome).map_or((0, 0), |l| (l.quantos, l.valor));
    let mudou = nomes
        .into_iter()
        .filter_map(|nome| {
            let (a, b) = (de(cobradas, nome), de(agora, nome));
            (a.1 != b.1).then(|| Mudou { nome: nome.into(), clientes: (a.0, b.0), valor: (a.1, b.1) })
        })
        .collect();
    Some(Hoje { total, mudou })
}

impl Banco {
    pub async fn marca_do_faturamento(&self) -> sqlx::Result<String> {
        sqlx::query_scalar(
            "SELECT CONCAT_WS('-', CURDATE(),
               (SELECT COALESCE(SUM(CRC32(JSON_ARRAY(id, nome, slug, natureza, unidade_cobranca, ativo))), 0) FROM sistemas),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, sistema_id, revenda_id, nome, preco_base, unidades_inclusas,
                   valor_excedente_unidade, limite_unidades, ordem, vigencia_inicio, vigencia_fim))), 0)) FROM precos_atacado),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(cliente_id, sistema_id, ativo, faturavel))), 0)) FROM cliente_sistema),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, nome, revenda_id, ativo))), 0)) FROM clientes WHERE deleted_at IS NULL),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(cliente_id, sistema_id, status))), 0)) FROM cliente_contratos),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, cliente_id, modulo_id, status, valor_mensal, data_inicio, data_fim))), 0))
                  FROM cliente_modulo),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, nome, ativo, cobranca_por_cliente, dia_vencimento))), 0))
                  FROM revendas WHERE deleted_at IS NULL),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, revenda_id, valor, status, data_vencimento, data_pagamento, competencia,
                   mp_payment_id))), 0)) FROM cobrancas WHERE tipo = 'locacao_sistema'),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(MAX(id), 0)) FROM faturamento_snapshot))",
        )
        .fetch_one(self.pool())
        .await
    }

    pub async fn faturamento(&self, mes: Mes) -> sqlx::Result<Ciclo> {
        // Antes de ler: mudança que chegar no meio deixa a marca velha, e a tela lê de novo.
        let marca = self.marca_do_faturamento().await?;
        let atual = Mes::de(registro::agora().date());
        let mut c = self.pool().acquire().await?;
        let mut contas = calcular(&mut c, mes).await?;

        let conhecidos: HashMap<String, (Id, String, Option<String>)> = sqlx::query("SELECT id, nome, slug, unidade_cobranca FROM sistemas")
            .fetch_all(&mut *c)
            .await?
            .iter()
            .map(|l| Ok((l.try_get("nome")?, (l.try_get("id")?, l.try_get("slug")?, texto(l, "unidade_cobranca")?))))
            .collect::<sqlx::Result<_>>()?;
        let mut revendas = vec![];
        for l in sqlx::query(
            "SELECT b.id, b.revenda_id, r.nome, COALESCE(r.cobranca_por_cliente, 0) AS por_cliente, CAST(b.valor * 100 AS SIGNED) AS valor,
                    CAST(b.status AS CHAR) AS status, b.data_vencimento, b.data_pagamento, DATE(b.created_at) AS criada,
                    b.mp_payment_id IS NOT NULL AS boleto, b.detalhamento
               FROM cobrancas b LEFT JOIN revendas r ON r.id = b.revenda_id
              WHERE b.tipo = 'locacao_sistema' AND b.competencia = ? ORDER BY b.id",
        )
        .bind(mes.chave())
        .fetch_all(&mut *c)
        .await?
        {
            let id: Option<Id> = l.try_get("revenda_id")?;
            let valor = l.try_get("valor")?;
            let status: String = l.try_get("status")?;
            let vencimento = l.try_get("data_vencimento")?;
            let linhas = do_detalhamento(texto(&l, "detalhamento")?, &conhecidos);
            // A conta de agora só diz algo sobre o mês que ainda corre: nos passados os clientes já mudaram mesmo.
            let agora = contas.iter().position(|r| r.id.is_some() && r.id == id).map(|i| contas.remove(i));
            let hoje = match &agora {
                Some(r) if mes >= atual && status != "cancelado" && !linhas.is_empty() => comparar(&linhas, &r.linhas, valor),
                _ => None,
            };
            revendas.push(Revenda {
                id,
                nome: texto(&l, "nome")?.unwrap_or_else(|| "Revenda removida".into()),
                por_cliente: l.try_get::<i64, _>("por_cliente")? != 0,
                vencimento,
                linhas,
                total: valor,
                cobranca: Some(Cobranca {
                    id: l.try_get("id")?,
                    valor,
                    status,
                    vencimento,
                    pago_em: l.try_get("data_pagamento")?,
                    criada_em: l.try_get("criada")?,
                    boleto: l.try_get::<i64, _>("boleto")? != 0,
                }),
                hoje,
            });
        }
        let fechadas = fechadas(&mut c, mes).await?;
        contas.iter_mut().for_each(|r| r.fechar(&fechadas));
        let sem_clientes = contas.iter().filter(|r| r.linhas.is_empty()).map(|r| r.nome.clone()).collect();
        revendas.extend(contas.into_iter().filter(|r| !r.linhas.is_empty()));
        revendas.sort_by_key(|r| (r.nome.to_lowercase(), r.cobranca.as_ref().map(|c| c.id)));
        for l in revendas.iter_mut().flat_map(|r| &mut r.linhas) {
            l.marca = self.icone(&l.slug);
        }

        let meses = sqlx::query(
            "SELECT competencia, CAST(SUM(IF(status = 'cancelado', 0, valor)) * 100 AS SIGNED) AS valor,
                    CAST(SUM(status <> 'cancelado') AS SIGNED) AS cobrancas
               FROM cobrancas WHERE tipo = 'locacao_sistema' AND competencia IS NOT NULL
              GROUP BY competencia ORDER BY competencia DESC LIMIT ?",
        )
        .bind(MESES)
        .fetch_all(&mut *c)
        .await?
        .iter()
        .map(|l| Ok(Cobrado { competencia: l.try_get("competencia")?, valor: l.try_get("valor")?, cobrancas: l.try_get("cobrancas")? }))
        .collect::<sqlx::Result<_>>()?;
        Ok(Ciclo { marca, competencia: mes.chave(), atual: atual.chave(), revendas, sem_clientes, meses })
    }
}

/// A planilha: uma linha por produto de cada revenda, o mesmo que está na tela.
/// Ponto e vírgula e a marca no começo: é como o Excel em português abre certo.
pub fn planilha(ciclo: &Ciclo) -> String {
    let valor = |c: i64| format!("{},{:02}", c / 100, c % 100);
    let mut t = String::from("\u{feff}Revenda;Produto;Clientes cobrados;O que se conta;Preço;Conta;Licença;Módulos;Total;Situação;Vencimento\n");
    for r in &ciclo.revendas {
        let situacao = r.cobranca.as_ref().map(|c| match c.status.as_str() {
            "pago" => "paga",
            "cancelado" => "cancelada",
            _ => "cobrada",
        });
        for l in &r.linhas {
            let daqui = match l.situacao {
                Situacao::Cobra => "a cobrar",
                Situacao::SemPreco => "sem preço",
                Situacao::SemCliente => "sem cliente a cobrar",
                Situacao::JaFechada => "já fechada",
            };
            let celulas = [
                r.nome.clone(),
                l.nome.clone(),
                l.quantos.to_string(),
                l.unidade.clone().unwrap_or_default(),
                l.preco.clone().unwrap_or_default(),
                l.calculo.clone().unwrap_or_default(),
                valor(l.licenca),
                valor(l.valor_modulos),
                valor(l.valor),
                situacao.unwrap_or(daqui).into(),
                r.vencimento.format("%d/%m/%Y").to_string(),
            ];
            t.push_str(&celulas.iter().map(|c| celula(c)).collect::<Vec<_>>().join(";"));
            t.push('\n');
        }
    }
    t
}
fn celula(texto: &str) -> String {
    // Nome que começa como fórmula seria executado pelo Excel.
    let texto = if texto.starts_with(['=', '+', '-', '@', '\t', '\r']) { format!("'{texto}") } else { texto.to_owned() };
    if texto.contains([';', '"', '\n', '\r']) { format!("\"{}\"", texto.replace('"', "\"\"")) } else { texto }
}

// ---- o que se grava -------------------------------------------------------------------------

#[derive(Debug, Clone, Deserialize)]
pub struct Escolhida {
    pub id: Id,
    /// O total que a pessoa viu. Se a conta mudou nesse meio-tempo, ela confere de novo.
    pub total: i64,
}
#[derive(Debug, Clone, Deserialize)]
pub struct Pedido {
    pub competencia: String,
    pub revendas: Vec<Escolhida>,
}

/// Dinheiro como o PHP escreve em JSON: 100 e 99.9.
fn numero(centavos: i64) -> Value {
    if centavos % 100 == 0 { json!(centavos / 100) } else { json!(centavos as f64 / 100.0) }
}

impl Acao {
    /// Uma cobrança por revenda escolhida. Ou saem todas, ou não sai nenhuma.
    pub async fn gerar_faturamento(&mut self, p: Pedido) -> Feito<String> {
        let Some(mes) = Mes::ler(&p.competencia) else { return regra("Escolha um mês válido.") };
        if p.revendas.is_empty() {
            return regra("Escolha ao menos uma revenda.");
        }
        let chave = mes.chave();
        let quem = self.quem.clone();
        // Trancadas antes da conta: dois pedidos ao mesmo tempo entram em fila, e o segundo vê a cobrança do primeiro.
        let _: Vec<Id> = sqlx::query_scalar("SELECT id FROM revendas ORDER BY id FOR UPDATE").fetch_all(self.conexao()).await?;
        let mut contas = calcular(self.conexao(), mes).await?;
        let fechadas = fechadas(self.conexao(), mes).await?;
        contas.iter_mut().for_each(|r| r.fechar(&fechadas));
        let cobradas = cobradas(self.conexao(), mes).await?;

        let mut feitas = HashSet::new();
        let mut soma = 0;
        for e in &p.revendas {
            if !feitas.insert(e.id) {
                continue;
            }
            let Some(r) = contas.iter().find(|r| r.id == Some(e.id)) else {
                return regra("Uma das revendas não está mais ativa. Confira a lista e gere de novo.");
            };
            if cobradas.contains(&e.id) {
                return regra(format!("{} já foi cobrada neste mês. Confira a lista e gere de novo.", r.nome));
            }
            if r.total <= 0 {
                return regra(format!("{} não tem valor a cobrar neste mês.", r.nome));
            }
            if r.total != e.total {
                return regra(format!(
                    "O valor de {} mudou de {} para {} enquanto você conferia. Veja de novo antes de gerar.",
                    r.nome,
                    em_reais(e.total),
                    em_reais(r.total)
                ));
            }
            self.cobrar(e.id, r, mes, &quem).await?;
            soma += r.total;
        }

        let n = feitas.len();
        registro::anotar_solta(self.conexao(), &quem, "faturamento", "gerou", &format!("competência {chave} · {n} cobrança(s)")).await?;
        let aviso = Aviso::do_faturamento(&chave, n, &em_reais(soma));
        for para in self.quem_ve_o_faturamento().await? {
            self.avisar(Some(para), &aviso).await?;
        }
        Ok(if n == 1 { "1 cobrança gerada.".into() } else { format!("{n} cobranças geradas.") })
    }

    async fn cobrar(&mut self, revenda: Id, r: &Revenda, mes: Mes, quem: &crate::sessao::Quem) -> Feito<()> {
        let mut linhas: Vec<&Linha> = r.linhas.iter().filter(|l| l.situacao == Situacao::Cobra).collect();
        linhas.sort_by_key(|l| l.sistema);
        let mut fechadas = vec![];
        let mut itens = vec![];
        for l in linhas {
            let modulos: Vec<Value> = l
                .modulos
                .iter()
                .map(|m| json!({"codigo": m.codigo, "nome": m.nome, "clientes": m.clientes, "valor": numero(m.valor)}))
                .collect();
            // Meio centavo sobe, como o `round` do PHP.
            let unitario = (l.licenca * 2 + l.quantos) / (l.quantos * 2);
            let campos: Campos = vec![
                ("competencia", mes.chave().into()),
                ("sistema_id", l.sistema.into()),
                ("revenda_id", revenda.into()),
                ("clientes_ativos", l.quantos.into()),
                ("valor_unitario", dinheiro(Some(unitario))?),
                ("valor_licenciamento", dinheiro(Some(l.licenca))?),
                ("valor_modulos", dinheiro(Some(l.valor_modulos))?),
                ("detalhe_modulos", (!modulos.is_empty()).then(|| Value::from(modulos.clone()).to_string()).into()),
                ("total", dinheiro(Some(l.valor))?),
            ];
            let id = registro::inserir_sem_auditoria(self.conexao(), "faturamento_snapshot", campos).await?;
            fechadas.push(id);
            let nomes: Vec<&str> = l.clientes.iter().filter(|c| c.fora.is_none()).map(|c| c.nome.as_str()).collect();
            itens.push(json!({
                "status": "gerado", "sistema": l.nome, "tier": l.preco, "clientes_ativos": l.quantos, "clientes": nomes,
                "valor": numero(l.valor), "valor_licenciamento": numero(l.licenca), "valor_modulos": numero(l.valor_modulos),
                "modulos": modulos, "snapshot_id": id,
            }));
        }
        let conta: Option<Id> =
            sqlx::query_scalar("SELECT conta_financeira_id FROM revendas WHERE id = ?").bind(revenda).fetch_one(self.conexao()).await?;
        let campos: Campos = vec![
            ("revenda_id", revenda.into()),
            ("descricao", format!("Licenciamento de sistemas Alfa — competência {}", mes.0.format("%m/%Y")).into()),
            ("valor", dinheiro(Some(r.total))?),
            ("data_vencimento", r.vencimento.into()),
            ("conta_financeira_id", conta.into()),
            ("status", "pendente".into()),
            ("tipo", "locacao_sistema".into()),
            ("competencia", mes.chave().into()),
            ("detalhamento", Value::from(itens).to_string().into()),
        ];
        let cobranca = registro::inserir(self.conexao(), quem, &COBRANCA, campos).await?;
        for id in fechadas {
            registro::regravar(self.conexao(), "faturamento_snapshot", id, vec![("cobranca_id", cobranca.into())]).await?;
        }
        Ok(())
    }

    async fn quem_ve_o_faturamento(&mut self) -> sqlx::Result<Vec<Id>> {
        sqlx::query_scalar(
            "SELECT DISTINCT u.id FROM users u
               JOIN perfil_user pu ON pu.user_id = u.id
               JOIN perfil_permissao pp ON pp.perfil_id = pu.perfil_id AND pp.ler = 1
               JOIN permissoes p ON p.id = pp.permissao_id AND p.recurso = 'faturamento'
              WHERE u.ativo = 1 AND u.deleted_at IS NULL AND u.revenda_id IS NULL ORDER BY u.id",
        )
        .fetch_all(self.conexao())
        .await
    }
}

#[cfg(test)]
mod testes {
    use super::*;

    fn preco(nome: &str, revenda: Option<Id>, base: i64, inclusas: Option<i64>, excedente: Option<i64>, limite: Option<i64>) -> Preco {
        Preco { id: 1, nome: nome.into(), revenda, base, inclusas, excedente, limite, vigente: true, ..Preco::default() }
    }

    #[test]
    fn o_mes_e_o_vencimento() {
        let dia = |t: &str| t.parse::<NaiveDate>().unwrap();
        for torto in ["", "2026", "2026-13", "2026-1", "26-12", "2026-12-01", "abcd-ef", "1999-01", "+026-01"] {
            assert_eq!(Mes::ler(torto), None, "{torto}");
        }
        let mes = |t: &str| Mes::ler(t).unwrap();
        assert_eq!(mes("2026-12").chave(), "2026-12");
        assert_eq!(mes("2026-12").vencimento(None), dia("2027-01-05"));
        assert_eq!(mes("2026-12").vencimento(Some(11)), dia("2027-01-11"));
        // Fevereiro não tem dia 31.
        assert_eq!(mes("2027-01").vencimento(Some(31)), dia("2027-02-28"));
        assert_eq!(Mes::de(dia("2026-12-28")), mes("2026-12"));
    }

    #[test]
    fn a_conta_por_extenso() {
        assert_eq!(por_extenso(&preco("x", None, 0, Some(0), Some(3333), None), 1200), "1.200 × R$ 33,33");
        assert_eq!(por_extenso(&preco("x", None, 9990, Some(3), None, Some(3)), 2), "R$ 99,90 fechado, até 3");
        assert_eq!(por_extenso(&preco("x", None, 1_000_000, None, None, None), 2), "R$ 10.000 fechado");
        assert_eq!(por_extenso(&preco("x", None, 10_000, Some(1), Some(1505), None), 4), "R$ 100 + 3 × R$ 15,05");
        assert_eq!(por_extenso(&preco("x", None, 10_000, Some(5), Some(1505), None), 4), "R$ 100, com 5 no preço");
        assert_eq!(em_reais(123_456_789), "R$ 1.234.567,89");
    }

    #[test]
    fn quem_entra_na_conta_de_cada_revenda() {
        let p = Produto { id: 1, nome: "P".into(), slug: "p".into(), unidade: None };
        let uso = |cliente, faturavel, contrato| Uso { cliente, nome: format!("C{cliente}"), faturavel, contrato };
        let usos = [uso(1, true, false), uso(2, false, false), uso(3, true, true)];
        let modulos = [Contratado { cliente: 1, codigo: "a".into(), nome: "A".into(), valor: 500 }, Contratado { cliente: 3, codigo: "a".into(), nome: "A".into(), valor: 700 }];
        let precos = [preco("Geral", None, 1000, None, None, None), preco("Dela", Some(9), 0, Some(0), Some(3333), None)];

        // Por cliente: fora só quem não é cobrado; o preço é o dela, e módulo não soma.
        let l = linha(&p, &precos, 9, true, &usos, &modulos);
        assert_eq!((l.quantos, l.valor, l.valor_modulos, l.preco.as_deref()), (2, 6666, 0, Some("Dela")));
        assert_eq!(l.clientes[1].fora, Some(Fora::NaoCobrado));
        // Nas outras: fora quem tem contrato com a Alfa, e os módulos dele também.
        let l = linha(&p, &precos, 5, false, &usos, &modulos);
        assert_eq!((l.quantos, l.licenca, l.valor_modulos, l.valor), (2, 1000, 500, 1500));
        assert_eq!(l.clientes[2].fora, Some(Fora::Contrato));
        assert_eq!(l.calculo.as_deref(), Some("R$ 10 fechado + módulos R$ 5"));
        // Por cliente e sem preço próprio: as faixas gerais não servem.
        assert_eq!(linha(&p, &precos, 5, true, &usos, &[]).situacao, Situacao::SemPreco);
        assert_eq!(linha(&p, &precos, 9, true, &usos[1..2], &[]).situacao, Situacao::SemCliente);
    }

    #[test]
    fn le_a_cobranca_antiga_e_a_nova() {
        let conhecidos = HashMap::from([("AlfaGym".to_owned(), (7, "alfagym".to_owned(), None))]);
        let l = do_detalhamento(
            Some(r#"[{"status":"gerado","sistema":"AlfaGym","tier":"Start","clientes_ativos":2,"clientes":["A","B"],"valor":99.9,"valor_licenciamento":90,"valor_modulos":9.9,"modulos":[{"codigo":"x","nome":"X","clientes":1,"valor":9.9}]},{"sistema":"Sumiu","valor":10}]"#.into()),
            &conhecidos,
        );
        assert_eq!((l[0].sistema, l[0].valor, l[0].licenca, l[0].valor_modulos, l[0].clientes.len()), (Some(7), 9990, 9000, 990, 2));
        assert_eq!((l[1].sistema, l[1].valor, l[1].licenca, l[1].quantos), (None, 1000, 1000, 0));
        assert!(do_detalhamento(Some("lixo".into()), &conhecidos).is_empty() && do_detalhamento(None, &conhecidos).is_empty());
    }

    #[test]
    fn a_planilha_abre_no_excel_sem_executar_nada() {
        assert_eq!(celula("=1+1"), "'=1+1");
        assert_eq!(celula("a;\"b\""), "\"a;\"\"b\"\"\"");
        assert_eq!(numero(10_000).to_string(), "100");
        assert_eq!(numero(9990).to_string(), "99.9");
    }
}
