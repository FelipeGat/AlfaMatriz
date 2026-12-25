//! O Monitor: o retrato que o AlfaMonitor entrega e os alertas que ele já mandou. Só leitura:
//! o que age (reiniciar VPS, sino, cadastros) fica no AlfaMonitor, por decisão do dono.
//!
//! Espelha `ApiDoMonitor` e `PainelDoMonitorController`. A chave de leitura não sai daqui: não vai
//! para a tela nem para o registro do servidor.

use std::collections::{BTreeMap, HashMap};
use std::sync::{Arc, Mutex};
use std::time::{Duration, Instant};

use reqwest::{StatusCode, Url};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};
use sqlx::Row;
use sqlx::mysql::MySqlRow;

use crate::banco::{Banco, quando};
use crate::dominio::{Id, Instante};
use crate::registro;

const CONTRATO: i64 = 1;
const VIVO: Duration = Duration::from_secs(30);
const DO_RELATORIO: Duration = Duration::from_secs(15 * 60);
/// Por quanto tempo o último retrato bom ainda serve, marcado como velho.
const ULTIMO_BOM: Duration = Duration::from_secs(24 * 3600);
const PRAZO: Duration = Duration::from_secs(5);
/// O relatório que venceu lá leva uns 8 s.
const PRAZO_DO_RELATORIO: Duration = Duration::from_secs(20);
const POR_PAGINA: &str = "200";
const PAGINAS_MAX: u64 = 50;
const TENTATIVAS_DA_LISTA: u32 = 3;

pub const FONTES: [&str; 3] = ["AlfaControl", "AlfaGym", "AlfaJornada"];
const KINDS: [&str; 5] = ["monitor", "metric", "device", "source", "hostinger"];

// ---- o que se pede --------------------------------------------------------------------------

#[derive(Debug, Clone, Copy, PartialEq, Default, Deserialize)]
pub enum Janela {
    #[default]
    #[serde(rename = "24h")]
    Dia,
    #[serde(rename = "7d")]
    Semana,
    #[serde(rename = "30d")]
    Mes,
}

impl Janela {
    pub fn chave(self) -> &'static str {
        match self {
            Janela::Dia => "24h",
            Janela::Semana => "7d",
            Janela::Mes => "30d",
        }
    }
}

/// Uma rota de leitura do AlfaMonitor, uma por tela.
#[derive(Debug, Clone, PartialEq)]
pub enum Rota {
    Geral,
    Hostinger,
    Acesso(&'static str),
    Servidor(String),
    Clientes,
    Cliente(String),
    /// Em aberto, ou o histórico de tantos dias.
    Incidentes { dias: Option<u32>, sev: Option<&'static str> },
    Relatorio(Janela),
}

impl Rota {
    fn caminho(&self) -> Vec<&str> {
        match self {
            Rota::Geral => vec!["visao-geral"],
            Rota::Hostinger => vec!["hostinger"],
            Rota::Acesso(_) => vec!["acesso"],
            Rota::Servidor(slug) => vec!["servidores", slug],
            Rota::Clientes => vec!["clientes"],
            Rota::Cliente(id) => vec!["clientes", id],
            Rota::Incidentes { .. } => vec!["incidentes"],
            Rota::Relatorio(_) => vec!["relatorio"],
        }
    }

    fn parametros(&self) -> Vec<(&'static str, String)> {
        match self {
            Rota::Acesso(fonte) => vec![("fonte", (*fonte).into())],
            Rota::Incidentes { dias, sev } => {
                let estado = if dias.is_some() { "historico" } else { "aberto" };
                let mut p = vec![("estado", estado.into())];
                p.extend(dias.map(|d| ("dias", d.to_string())));
                p.extend(sev.map(|s| ("sev", s.to_owned())));
                p
            }
            Rota::Relatorio(j) => vec![("janela", j.chave().into())],
            _ => vec![],
        }
    }

    /// Onde mora a lista paginada. `fontes` pagina os clientes dentro de cada fonte.
    fn lista(&self) -> Option<&'static str> {
        match self {
            Rota::Incidentes { .. } => Some("incidentes"),
            Rota::Clientes => Some("clientes"),
            Rota::Acesso(_) => Some("fontes"),
            Rota::Cliente(_) => Some("quedas_lista_7d"),
            _ => None,
        }
    }

    fn validade(&self) -> Duration {
        match self {
            Rota::Relatorio(Janela::Semana | Janela::Mes) => DO_RELATORIO,
            _ => VIVO,
        }
    }

    fn prazo(&self) -> Duration {
        if matches!(self, Rota::Relatorio(_)) { PRAZO_DO_RELATORIO } else { PRAZO }
    }

    /// Só o que a tela mostra passa daqui: sonda, rede e câmera ficam de fora do Matriz.
    fn forma(&self) -> Value {
        let barra = json!({ "pontos": [{ "inicio": 0, "estado": 0 }] });
        let total = json!({ "liberados": 0, "negados": 0 });
        let vps = json!({ "hostname": 0, "estado": 0, "estado_tipo": 0, "banda_pct": 0, "banda_usada_bytes": 0, "banda_cota_bytes": 0 });
        let monitor = json!({ "nome": 0, "tipo": 0, "alvo": 0, "estado": 0, "resp_ms": 0, "media_24h_ms": 0,
            "pct_no_ar_24h": 0, "pct_no_ar_30d": 0, "barra": barra });
        let servidor = json!({ "nome": 0, "slug": 0, "online": 0, "sev": 0, "cpu_pct": 0, "cpu_stat": { "media_24h_pct": 0, "pico_1h_pct": 0 },
            "mem_pct": 0, "mem_usada_bytes": 0, "mem_total_bytes": 0, "disco_pct": 0, "disco_usado_bytes": 0, "disco_total_bytes": 0,
            "load": [0], "steal_pct": 0, "vps": vps, "agente": 0,
            "discos": [{ "ponto": 0, "pct": 0, "usado_bytes": 0, "total_bytes": 0 }],
            "serie_1h": { "pontos": [{ "t": 0, "cpu": 0, "mem": 0 }] },
            "processos": [{ "comando": 0, "usuario": 0, "pid": 0, "cpu_pct": 0, "mem_pct": 0 }] });
        let na_fonte = json!([{ "fonte": 0, "cliente_id": 0 }]);
        let medida = json!({ "media_pct": 0, "pico_pct": 0, "pico_em": 0 });
        let mut forma = match self {
            Rota::Geral => json!({
                "topo": { "servidores_online": 0, "servidores_total": 0, "monitores_no_ar": 0, "monitores_total": 0,
                    "dispositivos_online": 0, "dispositivos_total": 0, "acessos_hoje": 0, "atencao_crit": 0, "atencao_warn": 0 },
                "atencao": [{ "sev": 0, "tipo": 0, "nome": 0, "detalhe": 0, "desde": 0,
                    "ref": { "cliente": 0, "servidor": 0, "id": 0, "acesso": na_fonte } }],
                "servidores": [servidor], "disponibilidade": [monitor],
                "acesso": [{ "fonte": 0, "online": 0, "total": 0, "coleta": 0, "ultima_coleta": 0, "hoje": total }],
            }),
            Rota::Hostinger => {
                let item = json!({ "nome": 0, "plano": 0, "dias": 0, "vence_em": 0, "renovacao_automatica": 0 });
                json!({ "configurada": 0, "erro_integracao": 0, "erro_vencimentos": 0, "assinaturas": [item], "dominios": [item] })
            }
            Rota::Acesso(_) => json!({ "fontes": [{ "fonte": 0, "online": 0, "total": 0, "coleta": 0, "ultima_coleta": 0,
                "totais": { "hoje": total, "d7": total, "d30": total },
                "clientes": [{ "cliente_id": 0, "nome": 0, "online": 0, "total": 0, "acessos_hoje": 0, "negados_hoje": 0,
                    "horario": 0, "fechado_agora": 0,
                    "aparelhos": [{ "id": 0, "nome": 0, "modelo": 0, "ip": 0, "estado": 0, "ultimo_ping": 0, "ping_ms": 0,
                        "pct_no_ar_24h": 0, "sino": 0, "barra": barra }] }] }] }),
            Rota::Servidor(_) => servidor,
            Rota::Clientes => json!({ "clientes": [{ "id": 0, "nome": 0, "acesso": na_fonte, "fontes": [0], "horario": 0, "sev": 0,
                "dispositivos_online": 0, "dispositivos_total": 0, "acessos_hoje": 0, "negados_hoje": 0, "servidores": 0, "monitores": 0 }] }),
            Rota::Cliente(_) => json!({ "nome": 0, "horario": 0, "dispositivos_online": 0, "dispositivos_total": 0,
                "acessos": { "hoje": total, "d7": total, "d30": total },
                "pct_no_ar_24h": 0, "pct_no_ar_7d": 0, "quedas_24h": 0, "quedas_7d": 0, "quedas_descontadas_7d": 0,
                "serie_30d": [{ "dia": 0, "liberados": 0, "negados": 0 }],
                "aparelhos": [{ "id": 0, "nome": 0, "fonte": 0, "estado": 0, "pct_no_ar_24h": 0, "pct_no_ar_7d": 0, "quedas_7d": 0 }],
                "quedas_lista_7d": [{ "aparelho": 0, "inicio": 0, "fim": 0, "duracao_s": 0 }],
                "servidores": [{ "nome": 0, "slug": 0, "online": 0, "sev": 0 }], "monitores": [{ "nome": 0, "estado": 0 }] }),
            Rota::Incidentes { .. } => json!({ "incidentes": [{ "id": 0, "aberto": 0, "sev": 0, "tipo": 0, "origem": 0, "nome": 0,
                "inicio": 0, "fim": 0, "duracao_s": 0, "recorrencia_7d": 0, "cliente": { "id": 0, "nome": 0, "acesso": na_fonte } }] }),
            Rota::Relatorio(_) => json!({
                "resumo": { "saude_geral": 0, "disponibilidade_media_pct": 0, "fora_do_ar_s": 0, "incidentes": 0, "monitores_total": 0,
                    "resposta_media_ms": 0, "servidores_saudaveis": 0, "servidores_total": 0, "servidores_atencao": 0, "servidores_criticos": 0 },
                "servidores": [{ "nome": 0, "slug": 0, "online": 0, "saude": 0, "amostras": 0,
                    "cpu": medida, "mem": medida, "disco": medida, "steal": medida }],
                "disponibilidade": [{ "nome": 0, "alvo": 0, "pct_no_ar": 0, "slo_pct": 0, "orcamento_usado_pct": 0, "quedas": 0,
                    "fora_do_ar_s": 0, "mttr_s": 0, "media_ms": 0 }],
                "dispositivos": [{ "fonte": 0, "online": 0, "total": 0, "offline_agora": [{ "aparelho": 0, "cliente": 0 }] }],
                "incidentes": [{ "monitor": 0, "http": 0, "inicio": 0, "fim": 0, "duracao_s": 0 }],
                "recomendacoes": [{ "severidade": 0, "categoria": 0, "titulo": 0, "escopo": 0, "confianca": 0, "detalhe": 0,
                    "evidencias": [0], "acao": 0 }],
            }),
        };
        forma["gerado_em"] = 0.into();
        forma
    }
}

fn recortar(v: &Value, forma: &Value) -> Value {
    match (v, forma) {
        (Value::Object(v), Value::Object(f)) => {
            f.iter().filter_map(|(c, f)| Some((c.clone(), recortar(v.get(c)?, f)))).collect()
        }
        (Value::Array(v), Value::Array(f)) => v.iter().map(|x| recortar(x, &f[0])).collect(),
        (Value::Object(_) | Value::Array(_), _) | (_, Value::Object(_) | Value::Array(_)) => Value::Null,
        (v, _) => v.clone(),
    }
}

// ---- a consulta -----------------------------------------------------------------------------

/// O que a tela recebe: o dado e a honestidade sobre ele.
#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Retrato {
    pub dados: Option<Arc<Value>>,
    /// Este é o último que chegou bem; a consulta de agora falhou.
    pub velho: bool,
    pub erro: Option<String>,
}

#[derive(Default)]
struct Guardado {
    dados: Option<Arc<Value>>,
    lido_em: Option<Instant>,
    /// Quantos alertas já tinham chegado: alerta novo pede retrato novo.
    alerta: Id,
    falhou: Option<(Instant, String)>,
}

enum Recusa {
    NaoExiste,
    Motivo(String),
}

fn motivo(frase: &str) -> Recusa {
    Recusa::Motivo(frase.into())
}

/// Por que a busca das páginas seguintes parou.
enum Parou {
    ListaMudou,
    Falhou(String),
}

pub struct Api {
    base: Option<Url>,
    chave: String,
    /// O endereço da tela do AlfaMonitor, para os links dos alertas.
    painel: Option<String>,
    http: reqwest::Client,
    guardados: Mutex<HashMap<String, Arc<tokio::sync::Mutex<Guardado>>>>,
}

impl Api {
    /// `ler` devolve o valor de uma variável do `.env` do AlfaMatriz.
    pub fn do_ambiente(ler: impl Fn(&str) -> Option<String>) -> Result<Self, String> {
        let painel = ler("ALFAMONITOR_URL");
        let chave = ler("ALFAMONITOR_API_TOKEN").unwrap_or_default();
        let base = match ler("ALFAMONITOR_API_URL").or_else(|| painel.clone()) {
            Some(url) if !chave.is_empty() => {
                let url = Url::parse(&format!("{}/api/v1/", url.trim().trim_end_matches('/')))
                    .map_err(|e| format!("ALFAMONITOR_API_URL inválida: {e}"))?;
                if url.scheme() != "http" {
                    // Sem isto a tela diria só "não respondeu", e ninguém acharia o porquê.
                    eprintln!("monitor: ALFAMONITOR_API_URL precisa ser http (a rede interna); este programa não fala https");
                }
                Some(url)
            }
            _ => None,
        };
        let http = reqwest::Client::builder()
            .connect_timeout(Duration::from_secs(3))
            .redirect(reqwest::redirect::Policy::none())
            .no_proxy()
            .build()
            .map_err(|e| e.to_string())?;
        Ok(Api { base, chave, painel, http, guardados: Mutex::default() })
    }

    /// `None`: o AlfaMonitor não conhece este servidor ou cliente.
    pub async fn buscar(&self, rota: &Rota, alerta: Id) -> Option<Retrato> {
        let Some(base) = &self.base else {
            return Some(Retrato {
                erro: Some(
                    "O Matriz ainda não tem o endereço e o token de leitura do AlfaMonitor (ALFAMONITOR_API_URL e ALFAMONITOR_API_TOKEN)."
                        .into(),
                ),
                ..Retrato::default()
            });
        };
        let chegou = Instant::now();
        let nome = endereco(base, rota, &[]).to_string();
        let vaga = self.guardados.lock().unwrap().entry(nome.clone()).or_default().clone();
        // Um por vez em cada rota: dez abas abertas fazem uma consulta, e as outras nove a aproveitam.
        let mut g = vaga.lock().await;
        if g.alerta >= alerta && g.lido_em.is_some_and(|em| em.elapsed() < rota.validade()) {
            return Some(Retrato { dados: g.dados.clone(), ..Retrato::default() });
        }
        if let Some((em, erro)) = &g.falhou
            && *em > chegou
        {
            return Some(g.ultimo_bom(erro.clone()));
        }
        match self.consultar(base, rota).await {
            Ok(dados) => {
                *g = Guardado { dados: Some(Arc::new(dados)), lido_em: Some(Instant::now()), alerta, falhou: None };
                self.esquecer_velhos();
                Some(Retrato { dados: g.dados.clone(), ..Retrato::default() })
            }
            Err(Recusa::NaoExiste) => {
                self.guardados.lock().unwrap().remove(&nome);
                None
            }
            Err(Recusa::Motivo(erro)) => {
                g.falhou = Some((Instant::now(), erro.clone()));
                let r = g.ultimo_bom(erro);
                if r.dados.is_none() {
                    self.guardados.lock().unwrap().remove(&nome);
                }
                Some(r)
            }
        }
    }

    fn esquecer_velhos(&self) {
        // Quem está trancado está em uso agora.
        self.guardados
            .lock()
            .unwrap()
            .retain(|_, v| v.try_lock().map_or(true, |g| g.lido_em.is_some_and(|em| em.elapsed() < ULTIMO_BOM)));
    }

    async fn pedir(&self, url: Url, prazo: Duration, aceita: &str) -> Result<reqwest::Response, String> {
        // O erro da biblioteca traz o endereço, e nunca os cabeçalhos: a chave não vai para o registro.
        self.http
            .get(url)
            .bearer_auth(&self.chave)
            .header("accept", aceita)
            .timeout(prazo)
            .send()
            .await
            .map_err(|e| e.to_string())
    }

    async fn consultar(&self, base: &Url, rota: &Rota) -> Result<Value, Recusa> {
        let onde = rota.caminho().join("/");
        let nao_respondeu = |e: String| {
            eprintln!("monitor: {onde}: {e}");
            motivo("O AlfaMonitor não respondeu.")
        };
        let pagina: &[_] = if rota.lista().is_some() { &[("por_pagina", POR_PAGINA)] } else { &[] };
        let r = self.pedir(endereco(base, rota, pagina), rota.prazo(), "application/json").await.map_err(nao_respondeu)?;
        let status = r.status();
        if status == StatusCode::NOT_FOUND {
            return Err(Recusa::NaoExiste);
        }
        if status == StatusCode::UNAUTHORIZED || status == StatusCode::FORBIDDEN {
            eprintln!("monitor: {onde}: o token de leitura foi recusado ({})", status.as_u16());
            return Err(motivo("O AlfaMonitor recusou o token de leitura do Matriz."));
        }
        let corpo = r.bytes().await.map_err(|e| nao_respondeu(e.to_string()))?;
        let dados = serde_json::from_slice::<Value>(&corpo).unwrap_or_default();
        if !status.is_success() || !(dados.is_object() || dados.is_array()) {
            return Err(if dados["erro"] == "retrato_indisponivel" {
                motivo("O AlfaMonitor está sem retrato recente (a coleta dele parou).")
            } else {
                Recusa::Motivo(format!("O AlfaMonitor respondeu com erro ({}).", status.as_u16()))
            });
        }
        // Contrato novo antes deste código: campo com nome mudado apareceria como zero.
        if dados["v"] != CONTRATO {
            eprintln!("monitor: {onde}: versão de contrato desconhecida ({})", dados["v"]);
            return Err(motivo("O AlfaMonitor mudou o formato da resposta; o Matriz precisa ser atualizado."));
        }
        let dados = match rota.lista() {
            // Lista pela metade parece lista inteira: melhor o último retrato completo, marcado velho.
            Some(lista) => self.lista_inteira(base, rota, lista, dados).await.map_err(|p| match p {
                Parou::ListaMudou => motivo("A lista do AlfaMonitor mudou durante a busca; tente de novo em instantes."),
                Parou::Falhou(e) => {
                    eprintln!("monitor: {onde}: {e}");
                    motivo("O AlfaMonitor não entregou a lista inteira.")
                }
            })?,
            None => dados,
        };
        Ok(recortar(&dados, &rota.forma()))
    }

    /// As páginas são de uma lista viva: um incidente novo empurra os outros e a página 2 repete o
    /// último da 1. O `total` denuncia, e aí a busca recomeça.
    async fn lista_inteira(&self, base: &Url, rota: &Rota, lista: &str, mut primeira: Value) -> Result<Value, Parou> {
        for tentativa in 1.. {
            match self.juntar(base, rota, lista, primeira).await {
                Err(Parou::ListaMudou) if tentativa < TENTATIVAS_DA_LISTA => {
                    primeira = self.pagina(base, rota, None).await?;
                }
                r => return r,
            }
        }
        unreachable!()
    }

    async fn juntar(&self, base: &Url, rota: &Rota, lista: &str, mut dados: Value) -> Result<Value, Parou> {
        let total = totais(&dados, lista);
        let paginas = paginas(&dados, lista);
        if paginas > PAGINAS_MAX {
            eprintln!("monitor: {lista}: {paginas} páginas passam da trava; o resto fica de fora");
        }
        for n in 2..=paginas.min(PAGINAS_MAX) {
            let mut proxima = self.pagina(base, rota, Some(n)).await?;
            // Fonte com menos páginas pode faltar na seguinte sem a lista ter mudado.
            if totais(&proxima, lista).iter().any(|(k, v)| total.get(k).is_some_and(|t| t != v)) {
                return Err(Parou::ListaMudou);
            }
            if lista == "fontes" {
                for mais in proxima["fontes"].as_array_mut().into_iter().flatten() {
                    let desta = dados["fontes"].as_array_mut().into_iter().flatten().find(|f| f["fonte"] == mais["fonte"]);
                    if let Some(f) = desta {
                        acrescentar(&mut f["clientes"], &mut mais["clientes"]);
                    }
                }
            } else {
                acrescentar(&mut dados[lista], &mut proxima[lista]);
            }
        }
        Ok(dados)
    }

    async fn pagina(&self, base: &Url, rota: &Rota, n: Option<u64>) -> Result<Value, Parou> {
        let n = n.map(|n| n.to_string());
        let mut extra = vec![("por_pagina", POR_PAGINA)];
        extra.extend(n.as_deref().map(|n| ("pagina", n)));
        let r = self.pedir(endereco(base, rota, &extra), rota.prazo(), "application/json").await.map_err(Parou::Falhou)?;
        let status = r.status();
        let corpo = r.bytes().await.map_err(|e| Parou::Falhou(e.to_string()))?;
        match serde_json::from_slice::<Value>(&corpo) {
            Ok(v) if status.is_success() && v["v"] == CONTRATO => Ok(v),
            _ => Err(Parou::Falhou(format!("página inválida ({})", status.as_u16()))),
        }
    }

    /// A planilha que o AlfaMonitor já monta, repassada como veio. Sem cache: exportar é gesto de uma pessoa.
    pub async fn exportar(&self, janela: Janela) -> Option<Vec<u8>> {
        let mut url = self.base.as_ref()?.join("relatorio/exportar").ok()?;
        url.query_pairs_mut().append_pair("janela", janela.chave()).append_pair("formato", "csv");
        let r = self.pedir(url, PRAZO_DO_RELATORIO, "text/csv").await.inspect_err(|e| eprintln!("monitor: exportar: {e}")).ok()?;
        if !r.status().is_success() {
            eprintln!("monitor: exportar: respondeu {}", r.status().as_u16());
            return None;
        }
        Some(r.bytes().await.ok()?.to_vec())
    }

    /// O `link` do alerta vem relativo. Sem a base configurada, a tela não oferece um que não abre.
    fn link(&self, relativo: Option<String>) -> Option<String> {
        let relativo = relativo.filter(|l| !l.trim().is_empty())?;
        Some(format!("{}/{}", self.painel.as_ref()?.trim_end_matches('/'), relativo.trim_start_matches('/')))
    }
}

impl Guardado {
    fn ultimo_bom(&self, erro: String) -> Retrato {
        let dados = self.dados.clone().filter(|_| self.lido_em.is_some_and(|em| em.elapsed() < ULTIMO_BOM));
        Retrato { velho: dados.is_some(), dados, erro: Some(erro) }
    }
}

fn endereco(base: &Url, rota: &Rota, extra: &[(&str, &str)]) -> Url {
    let mut url = base.clone();
    // Pedaço por pedaço: uma barra ou um "?" no nome não vira outro endereço.
    url.path_segments_mut().expect("endereço http tem caminho").pop_if_empty().extend(rota.caminho());
    let parametros = rota.parametros();
    if !parametros.is_empty() || !extra.is_empty() {
        let mut q = url.query_pairs_mut();
        q.extend_pairs(&parametros).extend_pairs(extra);
    }
    url
}

fn acrescentar(em: &mut Value, mais: &mut Value) {
    let Value::Array(mais) = mais.take() else { return };
    match em {
        Value::Array(em) => em.extend(mais),
        _ => *em = Value::Array(mais),
    }
}

/// O total que cada página diz ter a lista inteira; em `acesso`, o de cada fonte.
fn totais(d: &Value, lista: &str) -> BTreeMap<String, Value> {
    if lista != "fontes" {
        return [(String::new(), d["paginacao"]["total"].clone())].into();
    }
    let fontes = d["fontes"].as_array().into_iter().flatten();
    fontes.map(|f| (f["fonte"].as_str().unwrap_or_default().to_owned(), f["paginacao"]["total"].clone())).collect()
}

fn paginas(d: &Value, lista: &str) -> u64 {
    let de = |b: &Value| b["paginacao"]["paginas"].as_u64().unwrap_or(1).max(1);
    if lista == "fontes" { d["fontes"].as_array().into_iter().flatten().map(de).max().unwrap_or(1) } else { de(d) }
}

// ---- os alertas recebidos -------------------------------------------------------------------

/// O recorte da aba. Valor que não existe vira o padrão, como na tela do AlfaMatriz.
#[derive(Debug, Default, Deserialize)]
pub struct Recorte {
    #[serde(default)]
    pub kind: String,
    #[serde(default)]
    pub periodo: String,
    #[serde(default)]
    pub lembretes: String,
    #[serde(default)]
    pub pagina: String,
}

#[derive(Debug, Clone, Default, Serialize)]
pub struct DoQue {
    pub nome: String,
    pub kind: String,
    pub entity: String,
    pub link: Option<String>,
}

#[derive(Debug, Clone, Default, Serialize)]
pub struct Aberto {
    pub id: Id,
    pub o_que: DoQue,
    pub cliente: Option<String>,
    pub gravidade: String,
    pub detalhe: Option<String>,
    pub caiu_em: Option<Instante>,
    pub avisado_em: Option<Instante>,
}

#[derive(Debug, Clone, Default, Serialize)]
pub struct EventoRecebido {
    pub id: Id,
    pub o_que: DoQue,
    pub em: Option<Instante>,
    pub voltou: bool,
    pub lembrete: bool,
    pub fora_de_ordem: bool,
    /// A queda que esta volta encerra.
    pub caiu_em: Option<Instante>,
    pub gravidade: String,
    pub detalhe: Option<String>,
}

#[derive(Debug, Clone, Default, Serialize)]
pub struct Alertas {
    /// Tela vazia com o monitor mudo há dias não é boa notícia: a tela diz quando ele falou.
    pub ligado: bool,
    pub ultimo_recebido: Option<Instante>,
    pub fora: i64,
    pub criticos: i64,
    pub quedas_7d: i64,
    pub voltas_24h: i64,
    pub abertos: Vec<Aberto>,
    pub eventos: Vec<EventoRecebido>,
    pub total: i64,
    pub pagina: i64,
    pub paginas: i64,
}

const EVENTOS_POR_PAGINA: i64 = 30;
/// Vencimento e integração são o contrato com o fornecedor; `vps:` e `banda:` são o servidor, e ficam.
const SEM_ASSINATURAS: &str = " AND (a.kind <> 'hostinger' OR (a.entity NOT LIKE 'venc:%' AND a.entity <> 'integracao'))";

fn do_que(l: &MySqlRow, api: &Api) -> sqlx::Result<DoQue> {
    Ok(DoQue {
        nome: l.try_get("nome")?,
        kind: l.try_get("kind")?,
        entity: l.try_get("entity")?,
        link: api.link(l.try_get("link")?),
    })
}

fn detalhe(l: &MySqlRow) -> sqlx::Result<Option<String>> {
    Ok(l.try_get::<Option<String>, _>("body")?.filter(|b| !b.is_empty()))
}

impl Banco {
    /// O alerta mais novo que chegou. Mudou, o retrato guardado deixou de valer.
    pub async fn ultimo_alerta(&self) -> sqlx::Result<Id> {
        sqlx::query_scalar("SELECT CAST(COALESCE(MAX(id), 0) AS UNSIGNED) FROM monitor_eventos").fetch_one(self.pool()).await
    }

    pub async fn alertas_do_monitor(&self, r: &Recorte, ve_hostinger: bool, api: &Api) -> sqlx::Result<Alertas> {
        let agora = registro::agora();
        let ha = |dias: i64| agora - chrono::TimeDelta::days(dias);
        let kind = KINDS.iter().find(|k| **k == r.kind).copied();
        let periodo = r.periodo.parse().ok().filter(|d| [7, 30, 90].contains(d)).unwrap_or(7);
        let lembretes = matches!(r.lembretes.as_str(), "1" | "true" | "on" | "yes");
        // Só pedaços fixos entram no texto; o que a pessoa escolheu vai por parâmetro.
        let porta = if ve_hostinger { "" } else { SEM_ASSINATURAS };
        let tipo = if kind.is_some() { " AND a.kind = ?" } else { "" };
        let sem_lembrete = if lembretes { "" } else { " AND e.derived = 0" };

        let kpis = sqlx::query(sqlx::AssertSqlSafe(format!(
            "SELECT EXISTS (SELECT 1 FROM sistemas WHERE monitor_token_hash IS NOT NULL) AS ligado,
                    (SELECT created_at FROM monitor_eventos ORDER BY id DESC LIMIT 1) AS ultimo,
                    (SELECT COUNT(*) FROM monitor_alertas a WHERE a.aberto = 1{porta}) AS fora,
                    (SELECT COUNT(*) FROM monitor_alertas a WHERE a.aberto = 1 AND a.severity = 'critical'{porta}) AS criticos,
                    (SELECT COUNT(*) FROM monitor_eventos e JOIN monitor_alertas a ON a.id = e.monitor_alerta_id
                      WHERE e.derived = 0 AND e.resolved = 0 AND e.ocorreu_em >= ?{porta}) AS quedas,
                    (SELECT COUNT(*) FROM monitor_eventos e JOIN monitor_alertas a ON a.id = e.monitor_alerta_id
                      WHERE e.derived = 0 AND e.resolved = 1 AND e.ocorreu_em >= ?{porta}) AS voltas"
        )))
        .bind(ha(7))
        .bind(ha(1))
        .fetch_one(self.pool())
        .await?;

        let abertos = sqlx::query(sqlx::AssertSqlSafe(format!(
            "SELECT a.id, COALESCE(NULLIF(a.entity_name, ''), a.title) AS nome, a.kind, a.entity, a.link, a.severity, a.body,
                    a.caiu_em, a.ultimo_aviso_em, COALESCE(c.nome, a.cliente) AS cliente
               FROM monitor_alertas a LEFT JOIN clientes c ON c.id = a.cliente_id AND c.deleted_at IS NULL
              WHERE a.aberto = 1{porta}{tipo}
              ORDER BY FIELD(a.severity, 'info', 'warning', 'critical') DESC, a.caiu_em, a.id"
        )));
        let abertos = kind.iter().fold(abertos, |q, k| q.bind(*k)).fetch_all(self.pool()).await?;

        let de = format!(
            "FROM monitor_eventos e JOIN monitor_alertas a ON a.id = e.monitor_alerta_id
              WHERE e.ocorreu_em >= ?{porta}{tipo}{sem_lembrete}"
        );
        let total = sqlx::query_scalar(sqlx::AssertSqlSafe(format!("SELECT COUNT(*) {de}"))).bind(ha(periodo));
        let total: i64 = kind.iter().fold(total, |q, k| q.bind(*k)).fetch_one(self.pool()).await?;
        let paginas = (total + EVENTOS_POR_PAGINA - 1).max(0) / EVENTOS_POR_PAGINA;
        let pagina = r.pagina.parse().unwrap_or(1).clamp(1, paginas.max(1));
        let eventos = sqlx::query(sqlx::AssertSqlSafe(format!(
            "SELECT e.id, COALESCE(NULLIF(a.entity_name, ''), a.title) AS nome, a.kind, a.entity, a.link, e.severity, e.body,
                    e.ocorreu_em, e.resolved, e.derived, e.aplicado,
                    (SELECT q.ocorreu_em FROM monitor_eventos q WHERE e.resolved = 1 AND q.event_id = e.incident_id) AS caiu_em
               {de} ORDER BY e.ocorreu_em DESC, e.event_id DESC LIMIT ? OFFSET ?"
        )))
        .bind(ha(periodo));
        let eventos = kind
            .iter()
            .fold(eventos, |q, k| q.bind(*k))
            .bind(EVENTOS_POR_PAGINA)
            .bind((pagina - 1) * EVENTOS_POR_PAGINA)
            .fetch_all(self.pool())
            .await?;

        Ok(Alertas {
            ligado: kpis.try_get::<i64, _>("ligado")? != 0,
            ultimo_recebido: quando(&kpis, "ultimo")?,
            fora: kpis.try_get("fora")?,
            criticos: kpis.try_get("criticos")?,
            quedas_7d: kpis.try_get("quedas")?,
            voltas_24h: kpis.try_get("voltas")?,
            abertos: abertos
                .iter()
                .map(|l| {
                    Ok(Aberto {
                        id: l.try_get("id")?,
                        o_que: do_que(l, api)?,
                        cliente: l.try_get("cliente")?,
                        gravidade: l.try_get("severity")?,
                        detalhe: detalhe(l)?,
                        caiu_em: quando(l, "caiu_em")?,
                        avisado_em: quando(l, "ultimo_aviso_em")?,
                    })
                })
                .collect::<sqlx::Result<_>>()?,
            eventos: eventos
                .iter()
                .map(|l| {
                    let lembrete = l.try_get("derived")?;
                    Ok(EventoRecebido {
                        id: l.try_get("id")?,
                        o_que: do_que(l, api)?,
                        em: quando(l, "ocorreu_em")?,
                        voltou: l.try_get("resolved")?,
                        lembrete,
                        fora_de_ordem: !lembrete && !l.try_get::<bool, _>("aplicado")?,
                        caiu_em: quando(l, "caiu_em")?,
                        gravidade: l.try_get("severity")?,
                        detalhe: detalhe(l)?,
                    })
                })
                .collect::<sqlx::Result<_>>()?,
            total,
            pagina,
            paginas,
        })
    }
}

/// O que a demonstração mostra passa pelo mesmo recorte.
pub fn da_demo(rota: &Rota, dados: &Value) -> Retrato {
    Retrato { dados: Some(Arc::new(recortar(dados, &rota.forma()))), ..Retrato::default() }
}
