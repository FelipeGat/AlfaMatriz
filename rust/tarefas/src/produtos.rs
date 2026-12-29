//! Produtos: o que a Alfa vende, quanto cada um rende e como é cobrado das revendas. E os sistemas de
//! uso interno, que só existem para a tarefa ter onde apontar.
//! Espelha `ProdutoController`, `SistemaController`, `PrecoAtacadoController` e as contas de `Sistema`.

use std::collections::{BTreeMap, HashMap, HashSet};
use std::net::{IpAddr, Ipv4Addr};
use std::path::Path;

use chrono::{Datelike, Months, NaiveDate, NaiveDateTime};
use image::{ImageFormat, ImageReader, Limits};
use serde::{Deserialize, Serialize};
use serde_json::Value;
use sqlx::{MySqlConnection, Row};

use crate::acoes::{Acao, Erro, Feito, ate, dia, limpo, presente, regra};
use crate::banco::{Banco, marca_enviada, texto};
use crate::dominio::Id;
use crate::funil::{Opcao, dinheiro};
use crate::matriz;
use crate::registro::{self, Campos, PRECO, SISTEMA, Valor};
use crate::sessao::Chaveiro;

const SEM_SISTEMA: Erro = Erro::NaoAchou("Este sistema não existe mais.");
/// O que a tela mostra do histórico antes de mandar para a Auditoria.
const EVENTOS: usize = 12;
const PESO_DO_ICONE: usize = 512 * 1024;

// ---- o que a tela lê ------------------------------------------------------------------------

/// Um preço de atacado: quanto a Alfa cobra da revenda. Dinheiro sempre em centavos.
#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Preco {
    pub id: Id,
    pub nome: String,
    /// Vazio é o padrão, que vale para todas.
    pub revenda: Option<Id>,
    pub revenda_nome: Option<String>,
    pub base: i64,
    pub inclusas: Option<i64>,
    pub excedente: Option<i64>,
    /// Até quantas unidades ele atende. Vazio não tem teto.
    pub limite: Option<i64>,
    pub ordem: i64,
    pub inicio: Option<NaiveDate>,
    pub fim: Option<NaiveDate>,
    pub vigente: bool,
}

impl Preco {
    fn comporta(&self, unidades: i64) -> bool {
        self.limite.is_none_or(|l| unidades <= l)
    }

    pub(crate) fn mensalidade(&self, unidades: i64) -> i64 {
        let sobra = (unidades - self.inclusas.unwrap_or(0)).max(0);
        self.base + self.excedente.map_or(0, |v| v * sobra)
    }
}

/// O preço que uma revenda paga por esta quantidade: o primeiro, na ordem, que a comporta.
/// O preço só dela e os padrões disputam a mesma fila. É a conta que o fechamento do mês faz.
pub(crate) fn preco_de(precos: &[Preco], revenda: Option<Id>, unidades: i64) -> Option<&Preco> {
    let mut fila: Vec<&Preco> = precos.iter().filter(|p| p.vigente && (p.revenda.is_none() || p.revenda == revenda)).collect();
    fila.sort_by_key(|p| (p.ordem, p.id));
    let mut vistos = HashSet::new();
    fila.into_iter()
        // Para uma revenda, de dois preços com o mesmo nome só o primeiro conta.
        .filter(|p| revenda.is_none() || vistos.insert((p.revenda.is_some(), p.nome.as_str())))
        .find(|p| p.comporta(unidades))
}

/// O preço feito para esta revenda, e nenhum outro.
pub(crate) fn preco_so_dela(precos: &[Preco], revenda: Id) -> Option<&Preco> {
    precos.iter().filter(|p| p.vigente && p.revenda == Some(revenda)).min_by_key(|p| (p.ordem, p.id))
}

/// Quanto uma revenda paga por mês por um produto.
#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Parte {
    /// Vazio é a venda direta da Alfa.
    pub revenda: Option<Id>,
    pub nome: Option<String>,
    pub clientes: i64,
    /// Sem preço que atenda a quantidade, ela não é cobrada.
    pub preco: Option<String>,
    pub valor: i64,
}

#[derive(Debug, Clone, Default, Serialize)]
pub struct Produto {
    pub id: Id,
    pub nome: String,
    pub slug: String,
    /// O ícone enviado, e quando mudou.
    pub marca: Option<i64>,
    /// "produto", "interno" ou "vixcard".
    pub natureza: String,
    pub categoria: Option<String>,
    pub unidade: Option<String>,
    pub versao: Option<String>,
    pub responsavel: Option<String>,
    pub ativo: bool,
    pub desde: Option<NaiveDate>,
    pub base_url: Option<String>,
    pub url_acesso: Option<String>,
    /// Há chave de integração gravada. Ela nunca sai daqui.
    pub tem_chave: bool,
    pub capacidades: Vec<String>,
    /// Ninguém depende dele: ainda pode mudar entre produto e interno.
    pub muda_de_lado: bool,
    pub clientes: i64,
    pub cancelados: i64,
    /// O recorrente do mês: licenças e módulos.
    pub mensal: i64,
    pub mensal_modulos: i64,
    pub modulos: i64,
    /// Nenhum preço padrão vale hoje.
    pub sem_preco: bool,
    pub tarefas: i64,
    pub precos: Vec<Preco>,
    pub partes: Vec<Parte>,
}

#[derive(Debug, Serialize)]
pub struct Catalogo {
    /// Muda quando qualquer cadastro, preço, cliente ou módulo muda.
    pub marca: String,
    pub sistemas: Vec<Produto>,
    /// As revendas que podem ter preço próprio.
    pub revendas: Vec<Opcao>,
}

/// Uma mudança no cadastro ou nos preços, tirada da auditoria.
#[derive(Debug, Serialize)]
pub struct Evento {
    pub acao: String,
    /// O nome do preço, quando a mudança foi nele e não no cadastro.
    pub preco: Option<String>,
    pub por: String,
    pub em: NaiveDateTime,
    pub mudou: Vec<Mudou>,
}
#[derive(Debug, PartialEq, Serialize)]
pub struct Mudou {
    pub campo: String,
    pub de: Option<String>,
    pub para: Option<String>,
}
#[derive(Debug, Serialize)]
pub struct Historico {
    pub eventos: Vec<Evento>,
    pub mais: bool,
}

/// Soma o que cada revenda paga. Produto desligado não entra no fechamento: não vale nada.
fn partes(ativo: bool, precos: &[Preco], clientes: &BTreeMap<Option<Id>, i64>, nomes: &HashMap<Id, String>) -> Vec<Parte> {
    if !ativo {
        return vec![];
    }
    let mut partes: Vec<Parte> = clientes
        .iter()
        .map(|(&revenda, &clientes)| {
            let preco = preco_de(precos, revenda, clientes);
            Parte {
                revenda,
                nome: revenda.and_then(|r| nomes.get(&r).cloned()),
                clientes,
                preco: preco.map(|p| p.nome.clone()),
                valor: preco.map_or(0, |p| p.mensalidade(clientes)),
            }
        })
        .collect();
    partes.sort_by_key(|p| (-p.valor, -p.clientes));
    partes
}

/// Todos os preços, na ordem da fila de cada produto.
pub(crate) async fn precos_por_sistema(c: &mut MySqlConnection, hoje: NaiveDate) -> sqlx::Result<HashMap<Id, Vec<Preco>>> {
    let mut precos: HashMap<Id, Vec<Preco>> = HashMap::new();
    for l in sqlx::query(
        "SELECT p.id, p.sistema_id, p.nome, p.revenda_id, r.nome AS revenda_nome, CAST(p.preco_base * 100 AS SIGNED) AS base,
                CAST(p.unidades_inclusas AS SIGNED) AS inclusas, CAST(p.valor_excedente_unidade * 100 AS SIGNED) AS excedente,
                CAST(p.limite_unidades AS SIGNED) AS limite, CAST(p.ordem AS SIGNED) AS ordem, p.vigencia_inicio, p.vigencia_fim
           FROM precos_atacado p LEFT JOIN revendas r ON r.id = p.revenda_id ORDER BY p.ordem, p.id",
    )
    .fetch_all(c)
    .await?
    {
        let inicio: Option<NaiveDate> = l.try_get("vigencia_inicio")?;
        let fim: Option<NaiveDate> = l.try_get("vigencia_fim")?;
        precos.entry(l.try_get("sistema_id")?).or_default().push(Preco {
            id: l.try_get("id")?,
            nome: l.try_get("nome")?,
            revenda: l.try_get("revenda_id")?,
            revenda_nome: texto(&l, "revenda_nome")?,
            base: l.try_get("base")?,
            inclusas: l.try_get("inclusas")?,
            excedente: l.try_get("excedente")?,
            limite: l.try_get("limite")?,
            ordem: l.try_get("ordem")?,
            inicio,
            fim,
            vigente: inicio.is_none_or(|i| i <= hoje) && fim.is_none_or(|f| f >= hoje),
        });
    }
    Ok(precos)
}

impl Banco {
    pub async fn marca_dos_produtos(&self) -> sqlx::Result<String> {
        sqlx::query_scalar(
            "SELECT CONCAT_WS('-', CURDATE(),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, nome, slug, natureza, categoria, unidade_cobranca,
                   base_url, url_acesso, token IS NULL, ativo, versao, responsavel, data_cadastro, CAST(capacidades AS CHAR)))), 0))
                  FROM sistemas),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, sistema_id, revenda_id, nome, preco_base, unidades_inclusas,
                   valor_excedente_unidade, limite_unidades, ordem, vigencia_inicio, vigencia_fim))), 0)) FROM precos_atacado),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(cliente_id, sistema_id, ativo))), 0)) FROM cliente_sistema),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, revenda_id, ativo))), 0)) FROM clientes WHERE deleted_at IS NULL),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, cliente_id, modulo_id, status, valor_mensal, data_inicio, data_fim))), 0))
                  FROM cliente_modulo),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, nome))), 0)) FROM revendas WHERE deleted_at IS NULL),
               (SELECT COALESCE(SUM(CRC32(JSON_ARRAY(id, sistema_id))), 0) FROM tarefas
                 WHERE deleted_at IS NULL AND arquivada_em IS NULL AND status NOT IN ('concluida', 'cancelada')))",
        )
        .fetch_one(self.pool())
        .await
    }

    pub async fn catalogo(&self) -> sqlx::Result<Catalogo> {
        // Antes de ler: mudança que chegar no meio deixa a marca velha, e a tela lê de novo.
        let marca = self.marca_dos_produtos().await?;
        let hoje = registro::agora().date();
        let mes = hoje.with_day(1).unwrap_or(hoje);
        let fim_do_mes = (mes + Months::new(1)).pred_opt().unwrap_or(hoje);

        let mut precos = precos_por_sistema(&mut *self.pool().acquire().await?, hoje).await?;

        let mut ativos: HashMap<Id, BTreeMap<Option<Id>, i64>> = HashMap::new();
        for (sistema, revenda, n) in sqlx::query_as::<_, (Id, Option<Id>, i64)>(
            "SELECT v.sistema_id, c.revenda_id, COUNT(*) FROM cliente_sistema v JOIN clientes c ON c.id = v.cliente_id
              WHERE v.ativo = 1 AND c.ativo = 1 AND c.deleted_at IS NULL GROUP BY v.sistema_id, c.revenda_id",
        )
        .fetch_all(self.pool())
        .await?
        {
            ativos.entry(sistema).or_default().insert(revenda, n);
        }
        let mut modulos: HashMap<Id, i64> = sqlx::query_as::<_, (Id, i64)>(
            "SELECT d.sistema_id, CAST(COALESCE(SUM(m.valor_mensal), 0) * 100 AS SIGNED) FROM cliente_modulo m
               JOIN modulos d ON d.id = m.modulo_id
               JOIN clientes c ON c.id = m.cliente_id AND c.ativo = 1 AND c.deleted_at IS NULL
              WHERE m.status = 'ativo' AND (m.data_inicio IS NULL OR m.data_inicio <= ?) AND (m.data_fim IS NULL OR m.data_fim >= ?)
                AND EXISTS (SELECT 1 FROM cliente_sistema v WHERE v.cliente_id = m.cliente_id AND v.sistema_id = d.sistema_id AND v.ativo = 1)
              GROUP BY d.sistema_id",
        )
        .bind(fim_do_mes)
        .bind(mes)
        .fetch_all(self.pool())
        .await?
        .into_iter()
        .collect();

        let nomes: HashMap<Id, String> = sqlx::query_as("SELECT id, nome FROM revendas").fetch_all(self.pool()).await?.into_iter().collect();
        let revendas = sqlx::query_as::<_, (Id, String)>("SELECT id, nome FROM revendas WHERE deleted_at IS NULL ORDER BY nome, id")
            .fetch_all(self.pool())
            .await?
            .into_iter()
            .map(|(id, nome)| Opcao { id, nome })
            .collect();

        let sistemas = sqlx::query(
            "SELECT s.id, s.nome, s.slug, s.natureza, s.categoria, s.unidade_cobranca, s.versao, s.responsavel, s.ativo, s.data_cadastro,
                    s.base_url, s.url_acesso, s.token IS NOT NULL AS tem_chave, CAST(s.capacidades AS CHAR) AS capacidades,
                    (SELECT COUNT(*) FROM cliente_sistema v JOIN clientes c ON c.id = v.cliente_id AND c.deleted_at IS NULL
                      WHERE v.sistema_id = s.id) AS vinculos,
                    (SELECT COUNT(*) FROM cliente_sistema v JOIN clientes c ON c.id = v.cliente_id AND c.deleted_at IS NULL
                      WHERE v.sistema_id = s.id AND v.ativo = 0) AS cancelados,
                    (SELECT COUNT(*) FROM modulos d WHERE d.sistema_id = s.id
                        AND EXISTS (SELECT 1 FROM cliente_modulo m WHERE m.modulo_id = d.id AND m.status = 'ativo')) AS modulos,
                    (SELECT COUNT(*) FROM tarefas t WHERE t.sistema_id = s.id AND t.deleted_at IS NULL AND t.arquivada_em IS NULL
                        AND t.status NOT IN ('concluida', 'cancelada')) AS tarefas
               FROM sistemas s ORDER BY s.nome, s.id",
        )
        .fetch_all(self.pool())
        .await?
        .iter()
        .map(|l| {
            let id = l.try_get("id")?;
            let ativo = l.try_get("ativo")?;
            let slug: String = l.try_get("slug")?;
            let precos = precos.remove(&id).unwrap_or_default();
            let clientes = ativos.remove(&id).unwrap_or_default();
            let partes = partes(ativo, &precos, &clientes, &nomes);
            let mensal_modulos = if ativo { modulos.remove(&id).unwrap_or(0) } else { 0 };
            Ok(Produto {
                id,
                nome: l.try_get("nome")?,
                marca: self.icone(&slug),
                slug,
                natureza: l.try_get("natureza")?,
                categoria: texto(l, "categoria")?,
                unidade: texto(l, "unidade_cobranca")?,
                versao: texto(l, "versao")?,
                responsavel: texto(l, "responsavel")?,
                ativo,
                desde: l.try_get("data_cadastro")?,
                base_url: texto(l, "base_url")?,
                url_acesso: texto(l, "url_acesso")?,
                tem_chave: l.try_get::<i64, _>("tem_chave")? != 0,
                capacidades: matriz::capacidades(texto(l, "capacidades")?),
                muda_de_lado: precos.is_empty() && l.try_get::<i64, _>("vinculos")? == 0,
                clientes: clientes.values().sum(),
                cancelados: l.try_get("cancelados")?,
                mensal: partes.iter().map(|p| p.valor).sum::<i64>() + mensal_modulos,
                mensal_modulos,
                modulos: l.try_get("modulos")?,
                sem_preco: !precos.iter().any(|p| p.vigente && p.revenda.is_none()),
                tarefas: l.try_get("tarefas")?,
                precos,
                partes,
            })
        })
        .collect::<sqlx::Result<_>>()?;
        Ok(Catalogo { marca, sistemas, revendas })
    }

    /// Quem mexeu neste cadastro e nos preços dele. Só para quem vê a Auditoria.
    pub async fn historico_do_produto(&self, id: Id) -> sqlx::Result<Historico> {
        let mut eventos = sqlx::query(
            "SELECT acao, descricao, usuario_nome, auditavel_type LIKE '%PrecoAtacado' AS do_preco,
                    CAST(alteracoes AS CHAR) AS alteracoes, CAST(created_at AS DATETIME) AS quando
               FROM auditorias
              WHERE (auditavel_type = 'App\\\\Models\\\\Sistema' AND auditavel_id = ?)
                 OR (auditavel_type = 'App\\\\Models\\\\PrecoAtacado'
                     AND ? IN (JSON_UNQUOTE(JSON_EXTRACT(alteracoes, '$.sistema_id.para')), JSON_UNQUOTE(JSON_EXTRACT(alteracoes, '$.sistema_id.de'))))
              ORDER BY created_at DESC, id DESC LIMIT ?",
        )
        .bind(id)
        .bind(id.to_string())
        .bind(EVENTOS as u32 + 1)
        .fetch_all(self.pool())
        .await?
        .iter()
        .map(|l| {
            let do_preco = l.try_get::<i64, _>("do_preco")? != 0;
            Ok(Evento {
                acao: l.try_get("acao")?,
                preco: if do_preco { texto(l, "descricao")? } else { None },
                por: texto(l, "usuario_nome")?.unwrap_or_else(|| "Sistema".into()),
                em: l.try_get("quando")?,
                mudou: mudancas(texto(l, "alteracoes")?),
            })
        })
        .collect::<sqlx::Result<Vec<_>>>()?;
        let mais = eventos.len() > EVENTOS;
        eventos.truncate(EVENTOS);
        Ok(Historico { eventos, mais })
    }
}

/// O antes e o depois como gente lê. O valor da chave de integração nunca sai, nem cifrado.
fn mudancas(json: Option<String>) -> Vec<Mudou> {
    let Some(Value::Object(tudo)) = json.and_then(|j| serde_json::from_str(&j).ok()) else { return vec![] };
    tudo.into_iter()
        .filter_map(|(campo, par)| {
            let nome = match campo.as_str() {
                "nome" => "Nome",
                "slug" => "Identificador",
                "natureza" => "Uso",
                "categoria" => "Categoria",
                "unidade_cobranca" => "O que se conta para cobrar",
                "base_url" => "Endereço da API",
                "url_acesso" => "Link de acesso",
                "token" => "Chave de integração",
                "versao" => "Versão",
                "responsavel" => "Responsável",
                "data_cadastro" => "No catálogo desde",
                "ativo" => "Ativo",
                "preco_base" => "Preço",
                "unidades_inclusas" => "Unidades incluídas",
                "valor_excedente_unidade" => "Por unidade a mais",
                "limite_unidades" => "Limite de unidades",
                "vigencia_inicio" => "Vale desde",
                "vigencia_fim" => "Vale até",
                // Números de outras tabelas e listas técnicas não dizem nada a quem lê.
                _ => return None,
            };
            let ler = |lado: &str| legivel(&campo, par.get(lado)?);
            let (de, para) = (ler("de"), ler("para"));
            (de.is_some() || para.is_some()).then(|| Mudou { campo: nome.into(), de, para })
        })
        .collect()
}

fn legivel(campo: &str, valor: &Value) -> Option<String> {
    let cru = match valor {
        Value::Null => return None,
        Value::String(t) if t.trim().is_empty() => return None,
        Value::String(t) => t.clone(),
        Value::Bool(b) => u8::from(*b).to_string(),
        outro => outro.to_string(),
    };
    Some(match campo {
        "token" => "guardada".into(),
        "ativo" => if cru == "1" { "sim" } else { "não" }.into(),
        "natureza" => match cru.as_str() {
            "produto" => "produto".into(),
            "interno" => "sistema interno".into(),
            _ => "produto VixCard".into(),
        },
        "categoria" => cru.replace("saas", "SaaS").replace("crm", "CRM"),
        "preco_base" | "valor_excedente_unidade" => {
            let (inteiro, centavos) = cru.split_once('.').unwrap_or((&cru, "00"));
            format!("R$ {inteiro},{:0<2.2}", centavos)
        }
        "data_cadastro" | "vigencia_inicio" | "vigencia_fim" => cru
            .get(..10)
            .and_then(|d| d.parse::<NaiveDate>().ok())
            .map_or(cru, |d| d.format("%d/%m/%Y").to_string()),
        _ => cru,
    })
}

// ---- o que se grava -------------------------------------------------------------------------

/// O cadastro. Na edição, só o que veio muda.
#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default)]
pub struct Dados {
    #[serde(deserialize_with = "presente")]
    nome: Option<Option<String>>,
    /// Só na criação. Depois ele é o que amarra o ícone e a sincronização a este cadastro.
    slug: Option<String>,
    natureza: Option<String>,
    #[serde(deserialize_with = "presente")]
    categoria: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    unidade: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    versao: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    responsavel: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    desde: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    base_url: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    url_acesso: Option<Option<String>>,
    /// Em branco não mexe na que está gravada.
    chave: Option<String>,
    ativo: Option<bool>,
}

#[derive(Debug, Clone, Default, Deserialize)]
#[serde(default)]
pub struct DadosDoPreco {
    nome: Option<String>,
    revenda: Option<Id>,
    base: Option<i64>,
    inclusas: Option<i64>,
    excedente: Option<i64>,
    limite: Option<i64>,
    inicio: Option<String>,
    fim: Option<String>,
}

/// Como o Laravel tira o identificador do nome: sem acento, minúsculo, com hífens.
fn identificador(nome: &str) -> String {
    let mut s = String::new();
    for c in nome.to_lowercase().chars() {
        let letra = match c {
            'á' | 'à' | 'â' | 'ã' | 'ä' | 'å' | 'ª' => "a",
            'é' | 'è' | 'ê' | 'ë' => "e",
            'í' | 'ì' | 'î' | 'ï' => "i",
            'ó' | 'ò' | 'ô' | 'õ' | 'ö' | 'º' => "o",
            'ú' | 'ù' | 'û' | 'ü' => "u",
            'ç' => "c",
            'ñ' => "n",
            '@' => "-at-",
            c if c.is_ascii_alphanumeric() => {
                s.push(c);
                continue;
            }
            c if c.is_whitespace() || c == '-' || c == '_' => "-",
            _ => continue,
        };
        for l in letra.chars() {
            if l != '-' || !(s.is_empty() || s.ends_with('-')) {
                s.push(l);
            }
        }
    }
    s.trim_end_matches('-').to_owned()
}

fn endereco(texto: Option<String>, nome: &str, publico: bool) -> Feito<Option<String>> {
    let Some(t) = ate(texto, 255, nome)? else { return Ok(None) };
    let baixo = t.to_ascii_lowercase();
    let url = reqwest::Url::parse(&t).ok().filter(|_| baixo.starts_with("https://") || baixo.starts_with("http://"));
    let Some(casa) = url.as_ref().and_then(|u| u.host_str()) else {
        return regra(format!("{nome}: escreva o endereço inteiro, começando por https://."));
    };
    if publico {
        // A chave de integração viaja neste endereço a cada chamada.
        if !baixo.starts_with("https://") {
            return regra("O endereço precisa ser HTTPS.");
        }
        let interno = match casa.trim_matches(['[', ']']).parse::<IpAddr>() {
            Ok(IpAddr::V4(ip)) => de_dentro(ip),
            Ok(IpAddr::V6(ip)) => {
                ip.is_loopback() || ip.is_unspecified() || ip.is_unique_local() || ip.is_unicast_link_local()
                    || ip.to_ipv4_mapped().is_some_and(de_dentro)
            }
            Err(_) => casa == "localhost" || casa.ends_with(".localhost"),
        };
        if interno {
            return regra("O endereço não pode apontar para a própria máquina ou para a rede interna.");
        }
    }
    Ok(Some(t))
}

fn de_dentro(ip: Ipv4Addr) -> bool {
    ip.is_loopback() || ip.is_private() || ip.is_link_local() || ip.is_unspecified()
}

/// Como o cadastro está, para a edição que muda só um pedaço.
struct Atual {
    natureza: String,
    categoria: Option<String>,
    unidade: Option<String>,
}

/// O que só o produto tem: quem não é vendido não guarda categoria nem unidade de cobrança.
fn comercial(d: &Dados, atual: Option<&Atual>) -> Feito<Campos> {
    if atual.is_some() && d.natureza.is_none() && d.categoria.is_none() && d.unidade.is_none() {
        return Ok(vec![]);
    }
    let natureza = d.natureza.clone().or(atual.map(|a| a.natureza.clone())).unwrap_or_default();
    if !["produto", "interno", "vixcard"].contains(&natureza.as_str()) {
        return regra("Diga se é um produto ou um sistema interno.");
    }
    if natureza != "produto" {
        return Ok(vec![("natureza", natureza.into()), ("categoria", Valor::Nulo), ("unidade_cobranca", Valor::Nulo)]);
    }
    let categoria = limpo(d.categoria.clone().unwrap_or(atual.and_then(|a| a.categoria.clone())));
    let Some(categoria) = categoria.filter(|c| c == "saas" || c == "crm") else { return regra("Escolha a categoria: SaaS ou CRM.") };
    let unidade = ate(d.unidade.clone().unwrap_or(atual.and_then(|a| a.unidade.clone())), 255, "O que se cobra")?;
    let Some(unidade) = unidade else { return regra("Diga o que se conta para cobrar: academia ativa, funcionário, licença.") };
    Ok(vec![("natureza", natureza.into()), ("categoria", categoria.into()), ("unidade_cobranca", unidade.into())])
}

fn colunas(d: Dados, atual: Option<&Atual>, chaveiro: &Chaveiro) -> Feito<Campos> {
    let mut campos: Campos = vec![];
    if let Some(nome) = d.nome.clone() {
        let Some(nome) = ate(nome, 255, "Nome")? else { return regra("Diga o nome do sistema.") };
        campos.push(("nome", nome.into()));
    }
    campos.extend(comercial(&d, atual)?);
    if let Some(v) = d.base_url {
        campos.push(("base_url", endereco(v, "Endereço da API", true)?.into()));
    }
    if let Some(v) = d.url_acesso {
        campos.push(("url_acesso", endereco(v, "Link de acesso", false)?.into()));
    }
    if let Some(chave) = ate(d.chave, 4000, "Chave de integração")? {
        campos.push(("token", Valor::Segredo(chaveiro.cifrar(&chave).ok_or(Erro::Regra("Não consegui guardar a chave.".into()))?)));
    }
    if let Some(v) = d.versao {
        campos.push(("versao", ate(v, 255, "Versão")?.into()));
    }
    if let Some(v) = d.responsavel {
        campos.push(("responsavel", ate(v, 255, "Responsável")?.into()));
    }
    if let Some(v) = d.desde {
        campos.push(("data_cadastro", dia(v, "No catálogo desde")?.into()));
    }
    if let Some(v) = d.ativo {
        campos.push(("ativo", v.into()));
    }
    Ok(campos)
}

/// Cabe na coluna: até 99.999.999,99.
fn preco(centavos: Option<i64>, nome: &str) -> Feito<Valor> {
    match centavos {
        Some(v) if v < 0 => regra(format!("{nome}: o valor não pode ser negativo.")),
        Some(v) if v > 9_999_999_999 => regra(format!("{nome}: o valor é grande demais.")),
        v => dinheiro(v),
    }
}

fn unidades(n: Option<i64>, menor: i64, nome: &str) -> Feito<Valor> {
    match n {
        Some(v) if v < menor => regra(format!("{nome}: a partir de {menor}.")),
        Some(v) if v > i64::from(u32::MAX) => regra(format!("{nome}: o número é grande demais.")),
        v => Ok(v.into()),
    }
}

impl Acao {
    async fn identificador_livre(&mut self, nome: &str) -> Feito<String> {
        let base = Some(identificador(nome)).filter(|b| !b.is_empty()).unwrap_or_else(|| "sistema".into());
        let mut slug = base.clone();
        let mut n = 1;
        while self.tem_identificador(&slug).await? {
            n += 1;
            slug = format!("{base}-{n}");
        }
        Ok(slug)
    }

    async fn tem_identificador(&mut self, slug: &str) -> sqlx::Result<bool> {
        let n: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM sistemas WHERE slug = ?").bind(slug).fetch_one(self.conexao()).await?;
        Ok(n > 0)
    }

    pub async fn criar_produto(&mut self, mut d: Dados, chaveiro: &Chaveiro) -> Feito<Id> {
        d.nome = d.nome.or(Some(None));
        d.ativo = d.ativo.or(Some(true));
        let digitado = ate(d.slug.take(), 255, "Identificador")?;
        let mut campos = colunas(d.clone(), None, chaveiro)?;
        let slug = match digitado {
            None => self.identificador_livre(&d.nome.flatten().unwrap_or_default()).await?,
            Some(s) if !s.bytes().all(|b| b.is_ascii_alphanumeric() || b == b'-' || b == b'_') => {
                return regra("Identificador: só letras sem acento, números, hífen e sublinhado.");
            }
            Some(s) if self.tem_identificador(&s).await? => return regra(format!("O identificador «{s}» já é de outro sistema.")),
            Some(s) => s,
        };
        campos.push(("slug", slug.into()));
        // Nasce sem poder nenhum: o que ele sabe fazer se declara depois, um a um.
        campos.push(("capacidades", "[]".into()));
        let quem = self.quem.clone();
        Ok(registro::inserir(self.conexao(), &quem, &SISTEMA, campos).await?)
    }

    async fn trancar_produto(&mut self, id: Id) -> Feito<Atual> {
        let l = sqlx::query("SELECT natureza, categoria, unidade_cobranca FROM sistemas WHERE id = ? FOR UPDATE")
            .bind(id)
            .fetch_optional(self.conexao())
            .await?
            .ok_or(SEM_SISTEMA)?;
        Ok(Atual { natureza: l.try_get("natureza")?, categoria: texto(&l, "categoria")?, unidade: texto(&l, "unidade_cobranca")? })
    }

    pub async fn mudar_produto(&mut self, id: Id, d: Dados, chaveiro: &Chaveiro) -> Feito<()> {
        let atual = self.trancar_produto(id).await?;
        if d.natureza.as_ref().is_some_and(|n| *n != atual.natureza) {
            let dependem: i64 = sqlx::query_scalar(
                "SELECT (SELECT COUNT(*) FROM cliente_sistema v JOIN clientes c ON c.id = v.cliente_id AND c.deleted_at IS NULL WHERE v.sistema_id = ?)
                      + (SELECT COUNT(*) FROM precos_atacado WHERE sistema_id = ?)",
            )
            .bind(id)
            .bind(id)
            .fetch_one(self.conexao())
            .await?;
            if dependem > 0 {
                return regra("Este sistema já tem cliente ou preço de atacado. Tirá-lo do catálogo agora o removeria do faturamento sem aviso.");
            }
        }
        let campos = colunas(d, Some(&atual), chaveiro)?;
        let quem = self.quem.clone();
        registro::alterar(self.conexao(), &quem, &SISTEMA, id, campos).await?;
        Ok(())
    }

    /// O identificador, que é o nome do arquivo do ícone.
    pub async fn identificador_do_produto(&mut self, id: Id) -> Feito<String> {
        let slug: Option<String> = sqlx::query_scalar("SELECT slug FROM sistemas WHERE id = ?").bind(id).fetch_optional(self.conexao()).await?;
        slug.ok_or(SEM_SISTEMA)
    }

    pub async fn criar_preco(&mut self, sistema: Id, d: DadosDoPreco) -> Feito<Id> {
        if self.trancar_produto(sistema).await?.natureza != "produto" {
            return regra("Sistema interno não é cobrado de ninguém: ele não tem preço de atacado.");
        }
        if let Some(r) = d.revenda {
            let n: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM revendas WHERE id = ? AND deleted_at IS NULL").bind(r).fetch_one(self.conexao()).await?;
            if n == 0 {
                return regra("Esta revenda não existe mais.");
            }
        }
        let Some(nome) = ate(d.nome, 255, "Nome")? else { return regra("Dê um nome a este preço.") };
        if d.base.is_none() {
            return regra("Diga o preço por mês.");
        }
        let Some(inicio) = dia(d.inicio, "Vale desde")? else { return regra("Diga desde quando este preço vale.") };
        let fim = dia(d.fim, "Vale até")?;
        if fim.is_some_and(|f| f < inicio) {
            return regra("O preço não pode acabar antes de começar.");
        }
        // O preço feito para uma revenda vem antes dos que valem para todas. No fim da fila ele nunca seria usado.
        let ordem: i64 = if d.revenda.is_some() {
            0
        } else {
            sqlx::query_scalar("SELECT CAST(COALESCE(MAX(ordem), 0) + 1 AS SIGNED) FROM precos_atacado WHERE sistema_id = ?")
                .bind(sistema)
                .fetch_one(self.conexao())
                .await?
        };
        let campos: Campos = vec![
            ("sistema_id", sistema.into()),
            ("revenda_id", d.revenda.into()),
            ("nome", nome.into()),
            ("preco_base", preco(d.base, "Preço")?),
            ("unidades_inclusas", unidades(d.inclusas, 0, "Unidades inclusas")?),
            ("valor_excedente_unidade", preco(d.excedente, "Por unidade a mais")?),
            ("limite_unidades", unidades(d.limite, 1, "Limite de unidades")?),
            ("ordem", ordem.into()),
            ("vigencia_inicio", inicio.into()),
            ("vigencia_fim", fim.into()),
        ];
        let quem = self.quem.clone();
        Ok(registro::inserir(self.conexao(), &quem, &PRECO, campos).await?)
    }

    pub async fn excluir_preco(&mut self, sistema: Id, id: Id) -> Feito<()> {
        let achou: Option<Id> = sqlx::query_scalar("SELECT id FROM precos_atacado WHERE id = ? AND sistema_id = ? FOR UPDATE")
            .bind(id)
            .bind(sistema)
            .fetch_optional(self.conexao())
            .await?;
        achou.ok_or(Erro::NaoAchou("Este preço não existe mais."))?;
        let quem = self.quem.clone();
        Ok(registro::excluir(self.conexao(), &quem, &PRECO, id).await?)
    }
}

// ---- o ícone --------------------------------------------------------------------------------

/// A extensão pelo conteúdo, e não pelo nome. SVG fica de fora: ele pode levar código dentro.
fn formato_do_icone(bytes: &[u8]) -> Feito<&'static str> {
    const RECUSA: &str = "O ícone precisa ser uma imagem PNG, WebP ou JPG.";
    if bytes.len() > PESO_DO_ICONE {
        return regra("O ícone precisa ter até 512 KB.");
    }
    let extensao = match image::guess_format(bytes) {
        Ok(ImageFormat::Png) => "png",
        Ok(ImageFormat::WebP) => "webp",
        Ok(ImageFormat::Jpeg) => "jpg",
        _ => return regra(RECUSA),
    };
    let mut leitor = ImageReader::new(std::io::Cursor::new(bytes)).with_guessed_format()?;
    let mut limites = Limits::default();
    limites.max_image_width = Some(8000);
    limites.max_image_height = Some(8000);
    limites.max_alloc = Some(256 * 1024 * 1024);
    leitor.limits(limites);
    if leitor.decode().is_err() {
        return regra(RECUSA);
    }
    Ok(extensao)
}

/// Troca o ícone enviado. O nome é o identificador do sistema: é por ele que as telas o acham.
pub async fn gravar_icone(pasta: &Path, slug: &str, bytes: Vec<u8>) -> Feito<()> {
    let (bytes, extensao) = tokio::task::spawn_blocking(move || formato_do_icone(&bytes).map(|e| (bytes, e)))
        .await
        .map_err(|_| Erro::Regra("Não consegui ler esta imagem.".into()))??;
    let marcas = pasta.join("marcas");
    tokio::fs::create_dir_all(&marcas).await?;
    // Primeiro inteiro, com outro nome: envio que falha no meio não deixa o sistema sem ícone.
    let novo = marcas.join(format!(".{slug}.novo"));
    tokio::fs::write(&novo, bytes).await?;
    tokio::fs::rename(&novo, marcas.join(format!("{slug}.{extensao}"))).await?;
    apagar_icones(pasta, slug, Some(extensao)).await
}

pub async fn tirar_icone(pasta: &Path, slug: &str) -> Feito<()> {
    apagar_icones(pasta, slug, None).await
}

async fn apagar_icones(pasta: &Path, slug: &str, menos: Option<&str>) -> Feito<()> {
    for e in ["png", "webp", "jpg"] {
        if Some(e) == menos {
            continue;
        }
        match tokio::fs::remove_file(pasta.join("marcas").join(format!("{slug}.{e}"))).await {
            Err(e) if e.kind() != std::io::ErrorKind::NotFound => return Err(e.into()),
            _ => {}
        }
    }
    Ok(())
}

/// Quando o ícone enviado mudou pela última vez. Vai no endereço da imagem: trocado, a tela busca o novo.
pub fn versao_do_icone(pasta: &Path, slug: &str) -> Option<i64> {
    let mudou = marca_enviada(pasta, slug)?.metadata().ok()?.modified().ok()?;
    Some(mudou.duration_since(std::time::UNIX_EPOCH).map_or(1, |d| d.as_millis() as i64))
}

#[cfg(test)]
mod testes {
    use super::*;

    fn p(id: Id, revenda: Option<Id>, ordem: i64, base: i64, inclusas: Option<i64>, excedente: Option<i64>, limite: Option<i64>) -> Preco {
        Preco { id, nome: format!("p{id}"), revenda, ordem, base, inclusas, excedente, limite, vigente: true, ..Preco::default() }
    }

    #[test]
    fn a_revenda_paga_o_primeiro_preco_que_atende_a_quantidade() {
        let fila = [
            p(1, None, 1, 9900, Some(10), None, Some(10)),
            p(2, None, 2, 24_900, Some(30), None, Some(30)),
            p(3, None, 3, 49_900, None, None, None),
            p(4, Some(7), 0, 0, Some(0), Some(7990), None),
        ];
        let paga = |revenda, n| preco_de(&fila, revenda, n).map(|x| (x.id, x.mensalidade(n)));
        assert_eq!(paga(None, 10), Some((1, 9900)));
        assert_eq!(paga(None, 11), Some((2, 24_900)));
        assert_eq!(paga(Some(3), 500), Some((3, 49_900)));
        // A revenda 7 tem preço por cliente, que vem antes dos padrões.
        assert_eq!(paga(Some(7), 3), Some((4, 23_970)));
        // Ninguém atende: não é cobrada.
        assert_eq!(preco_de(&fila[..2], None, 31), None);
        let iguais = [p(1, Some(7), 0, 100, None, None, Some(2)), Preco { nome: "p1".into(), ..p(2, Some(7), 1, 200, None, None, None) }];
        assert_eq!(preco_de(&iguais, Some(7), 5), None);
        // Inclusas e excedente juntos.
        assert_eq!(p(5, None, 1, 80_000, Some(5), Some(4000), None).mensalidade(7), 88_000);
        assert_eq!(p(5, None, 1, 80_000, Some(5), Some(4000), None).mensalidade(5), 80_000);
    }

    #[test]
    fn produto_desligado_nao_rende() {
        let fila = [p(1, None, 1, 9900, None, None, None)];
        let clientes = BTreeMap::from([(Some(2), 4), (None, 1)]);
        assert!(partes(false, &fila, &clientes, &HashMap::new()).is_empty());
        let ligadas = partes(true, &fila, &clientes, &HashMap::from([(2, "Sul".to_owned())]));
        assert_eq!(ligadas.iter().map(|x| (x.nome.as_deref(), x.clientes, x.valor)).collect::<Vec<_>>(), [(Some("Sul"), 4, 9900), (None, 1, 9900)]);
    }

    #[test]
    fn o_identificador_sai_do_nome() {
        for (nome, slug) in [("Alfa Soluções", "alfa-solucoes"), ("  AlfaHome  2 ", "alfahome-2"), ("a_b--c", "a-b-c"), ("R&D @ casa!", "rd-at-casa"), ("…", "")] {
            assert_eq!(identificador(nome), slug, "{nome}");
        }
    }

    #[test]
    fn a_chave_so_viaja_para_endereco_publico_e_seguro() {
        let vai = |t: &str| endereco(Some(t.into()), "x", true);
        assert_eq!(vai("https://api.exemplo.com.br/v1").unwrap().as_deref(), Some("https://api.exemplo.com.br/v1"));
        for ruim in [
            "http://api.exemplo.com.br", "api.exemplo.com.br", "https:exemplo.com", "ftp://exemplo.com", "https://", "https://localhost/x",
            "https://127.0.0.1", "https://10.0.0.1", "https://172.16.0.1", "https://172.31.9.9", "https://192.168.0.1", "https://169.254.169.254",
            "https://[::1]", "https://0x7f.1",
        ] {
            assert!(vai(ruim).is_err(), "{ruim}");
        }
        assert!(vai("https://172.32.0.1").is_ok());
        assert_eq!(vai("  ").unwrap(), None);
        assert!(endereco(Some("http://exemplo.com".into()), "x", false).is_ok());
    }

    #[test]
    fn interno_nao_guarda_o_que_e_de_produto() {
        let d = |n: Option<&str>, u: Option<Option<&str>>| Dados {
            natureza: n.map(Into::into),
            unidade: u.map(|u| u.map(Into::into)),
            ..Dados::default()
        };
        let atual = Atual { natureza: "produto".into(), categoria: Some("saas".into()), unidade: Some("academia".into()) };
        assert!(comercial(&d(None, None), Some(&atual)).unwrap().is_empty());
        assert!(comercial(&d(None, Some(None)), Some(&atual)).is_err());
        assert_eq!(comercial(&d(None, Some(Some("aluno"))), Some(&atual)).unwrap()[2].1, "aluno".into());
        let c = comercial(&d(Some("interno"), Some(Some("aluno"))), Some(&atual)).unwrap();
        assert_eq!((&c[1].1, &c[2].1), (&Valor::Nulo, &Valor::Nulo));
        assert!(comercial(&d(Some("produto"), None), None).is_err());
        assert!(comercial(&d(Some("outra"), None), None).is_err());
        assert!(comercial(&d(None, None), None).is_err());
    }

    #[test]
    fn o_historico_nao_mostra_a_chave() {
        let m = mudancas(Some(
            r#"{"token":{"de":null,"para":"eyJpdiI6"},"ativo":{"de":1,"para":false},"preco_base":{"de":null,"para":"99.90"},"sistema_id":{"de":null,"para":3},"versao":{"de":"","para":null}}"#.into(),
        ));
        assert_eq!(m, [
            Mudou { campo: "Chave de integração".into(), de: None, para: Some("guardada".into()) },
            Mudou { campo: "Ativo".into(), de: Some("sim".into()), para: Some("não".into()) },
            Mudou { campo: "Preço".into(), de: None, para: Some("R$ 99,90".into()) },
        ]);
    }

    #[tokio::test]
    async fn o_icone_trocado_fica_no_lugar_do_outro() {
        let pasta = std::env::temp_dir().join(format!("icones-{}", std::process::id()));
        let feito = |f: ImageFormat| {
            let mut b = std::io::Cursor::new(vec![]);
            image::DynamicImage::new_rgb8(4, 4).write_to(&mut b, f).unwrap();
            b.into_inner()
        };
        gravar_icone(&pasta, "x", feito(ImageFormat::Png)).await.unwrap();
        assert!(marca_enviada(&pasta, "x").unwrap().ends_with("x.png"));
        gravar_icone(&pasta, "x", feito(ImageFormat::Jpeg)).await.unwrap();
        assert!(marca_enviada(&pasta, "x").unwrap().ends_with("x.jpg"));
        assert!(versao_do_icone(&pasta, "x").is_some());
        let mut mentira = feito(ImageFormat::Png);
        mentira.truncate(20);
        for ruim in [b"<svg/>".to_vec(), mentira, vec![0; PESO_DO_ICONE + 1], feito(ImageFormat::Gif)] {
            assert!(gravar_icone(&pasta, "x", ruim).await.is_err());
        }
        assert!(marca_enviada(&pasta, "x").is_some(), "a recusa não tira o que havia");
        tirar_icone(&pasta, "x").await.unwrap();
        assert_eq!(versao_do_icone(&pasta, "x"), None);
        std::fs::remove_dir_all(pasta).unwrap();
    }
}
