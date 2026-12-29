//! As portas: a tela, o quadro ao vivo e tudo o que se faz nele.
//!
//! Toda porta de dados exige o login do AlfaMatriz; toda porta que grava exige também o
//! token da sessão, que outro site não tem como saber.

use std::collections::BTreeMap;
use std::convert::Infallible;
use std::net::{IpAddr, SocketAddr};
use std::sync::Arc;
use std::time::Duration;

use axum::extract::{ConnectInfo, DefaultBodyLimit, FromRequestParts, Multipart, Path, Query, State};
use axum::http::request::Parts;
use axum::http::{HeaderMap, HeaderValue, StatusCode, Uri, header};
use axum::response::sse::{Event, KeepAlive, Sse};
use axum::response::{IntoResponse, Response};
use axum::routing::{delete, get, post, put};
use axum::{Json, Router};
use chrono::Utc;
use rust_embed::RustEmbed;
use serde::de::DeserializeOwned;
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};
use sqlx::Row;
use tokio_stream::wrappers::ReceiverStream;
use tower_http::compression::CompressionLayer;
use tower_http::set_header::SetResponseHeaderLayer;

use crate::acoes::{Acao, Campo, Casa, Erro, Movimento, Nova, regra};
use crate::agenda::{Faixa, Marcacao};
use crate::anexos::{self, Dono, Recebido};
use crate::ao_vivo::Publicador;
use crate::banco::{Achado, Banco, FiltroDoHistorico, Recorte, marca_enviada};
use crate::clientes::{self, Carteira};
use crate::clientes_demo;
use crate::demo::Demo;
use crate::dominio::*;
use crate::faturamento::{self, Ciclo, Mes};
use crate::faturamento_demo;
use crate::funil::{self, Funil, Historia};
use crate::funil_demo;
use crate::produtos::{self, Catalogo};
use crate::projetos::{Historia as HistoriaDoProjeto, Projetos};
use crate::projetos_demo;
use crate::contas::{self, Caixa};
use crate::contas_demo;
use crate::boletos::{self, Boletos};
use crate::boletos_demo;
use crate::mercadopago::MercadoPago;
use crate::despesas::{self, Despesas};
use crate::despesas_demo;
use crate::receitas::{self, Receitas};
use crate::receitas_demo;
use crate::produtos_demo;
use crate::registro::{self, PESSOA};
use crate::manutencao::{self, Atualizacoes, Erros, Programada};
use crate::manutencao_demo;
use crate::matriz::Contrato;
use crate::moldura::{self, Menu};
use crate::monitor::{self, Api, Janela, Rota};
use crate::monitor_demo;
use crate::regras;
use crate::sessao::{Chaveiro, Quem, Sessao, iguais};

/// A tela compilada vai dentro do programa: um arquivo só para publicar.
#[derive(RustEmbed)]
#[folder = "tela/dist"]
struct Tela;

#[derive(Clone)]
pub enum Fonte {
    Demo(Arc<Demo>),
    Banco { banco: Banco, chaveiro: Arc<Chaveiro>, casa: Arc<Casa>, monitor: Arc<Api>, contrato: Arc<Contrato>, mp: Arc<MercadoPago> },
}

#[derive(Clone)]
pub struct Estado {
    pub publicador: Arc<Publicador>,
    pub fonte: Fonte,
}

// ---- erros ----------------------------------------------------------------------------------

enum Falha {
    Acao(Erro),
    /// Sem login. Leva o endereço de entrar.
    Entrar(String),
    /// A tela ficou aberta de um login para outro.
    Token,
    Demo,
}

impl<E: Into<Erro>> From<E> for Falha {
    fn from(e: E) -> Self {
        Falha::Acao(e.into())
    }
}

impl IntoResponse for Falha {
    fn into_response(self) -> Response {
        let diz = |status: StatusCode, frase: String| (status, Json(json!({ "erro": frase }))).into_response();
        match self {
            Falha::Acao(Erro::Regra(f)) => diz(StatusCode::UNPROCESSABLE_ENTITY, f),
            Falha::Acao(Erro::Proibido(f)) => diz(StatusCode::FORBIDDEN, f),
            Falha::Acao(Erro::NaoAchou(f)) => diz(StatusCode::NOT_FOUND, f.into()),
            // O erro do banco fica no registro do servidor; a tela recebe só uma frase.
            Falha::Acao(Erro::Banco(e)) => {
                eprintln!("quadro: {e}");
                diz(StatusCode::SERVICE_UNAVAILABLE, "O banco não respondeu. Nada foi gravado; tente de novo.".into())
            }
            Falha::Acao(Erro::Arquivo(e)) => {
                eprintln!("quadro: arquivo: {e}");
                diz(StatusCode::INTERNAL_SERVER_ERROR, "Não deu para guardar o arquivo. Nada foi gravado.".into())
            }
            Falha::Entrar(url) => {
                (StatusCode::UNAUTHORIZED, Json(json!({ "erro": "Sua sessão terminou.", "entrar": url }))).into_response()
            }
            Falha::Token => diz(
                StatusCode::from_u16(419).unwrap_or(StatusCode::FORBIDDEN),
                "Você entrou de novo em outra aba. Recarregue esta página.".into(),
            ),
            Falha::Demo => diz(StatusCode::FORBIDDEN, "A demonstração não grava.".into()),
        }
    }
}

type Resposta<T = Json<Value>> = Result<T, Falha>;

fn sem_permissao() -> Falha {
    Falha::Acao(Erro::Proibido("Você não tem permissão para executar esta ação.".into()))
}

// ---- quem pede ------------------------------------------------------------------------------

/// Uma pessoa ligada que tem ao menos uma das telas daqui.
struct Ligado {
    sessao: Sessao,
}

/// Uma pessoa ligada que pode ler as tarefas.
struct Leitor(Ligado);

impl Ligado {
    fn quem(&self) -> &Quem {
        &self.sessao.quem
    }
}

/// O endereço de quem pede. Só o nginx da própria máquina pode dizer que é outro.
fn origem(partes: &Parts) -> Option<String> {
    let ponta = partes.extensions.get::<ConnectInfo<SocketAddr>>()?.0.ip();
    let encaminhado = partes.headers.get("x-forwarded-for").and_then(|v| v.to_str().ok());
    Some(de_fora(ponta, encaminhado).to_string())
}

/// O mais à direita que não é a própria máquina: o túnel fala com o nginx por dentro, e o nginx se
/// acrescenta à lista. O que vem à esquerda dele quem escreve é a pessoa, e não vale.
fn de_fora(ponta: IpAddr, encaminhado: Option<&str>) -> IpAddr {
    if !ponta.is_loopback() {
        return ponta;
    }
    encaminhado
        .and_then(|v| v.rsplit(',').map_while(|p| p.trim().parse::<IpAddr>().ok()).find(|ip| !ip.is_loopback()))
        .unwrap_or(ponta)
}

fn texto_do(cabecalhos: &HeaderMap, nome: header::HeaderName) -> String {
    cabecalhos.get(nome).and_then(|v| v.to_str().ok()).unwrap_or_default().to_owned()
}

impl FromRequestParts<Estado> for Ligado {
    type Rejection = Falha;

    async fn from_request_parts(partes: &mut Parts, e: &Estado) -> Result<Self, Falha> {
        let sessao = match &e.fonte {
            Fonte::Demo(_) => Sessao { id: String::new(), quem: crate::demo::quem(), token: String::new() },
            Fonte::Banco { banco, chaveiro, .. } => {
                // HTTP/2 pode mandar o cookie em pedaços.
                let cookie: Vec<&str> =
                    partes.headers.get_all(header::COOKIE).iter().filter_map(|v| v.to_str().ok()).collect();
                let agente = texto_do(&partes.headers, header::USER_AGENT);
                chaveiro
                    .quem(banco.pool(), &cookie.join("; "), origem(partes), agente)
                    .await?
                    .ok_or_else(|| Falha::Entrar(format!("{}/login", chaveiro.url)))?
            }
        };
        if !sessao.quem.entra() {
            return Err(sem_permissao());
        }
        Ok(Ligado { sessao })
    }
}

impl std::ops::Deref for Leitor {
    type Target = Ligado;
    fn deref(&self) -> &Ligado {
        &self.0
    }
}

impl FromRequestParts<Estado> for Leitor {
    type Rejection = Falha;

    async fn from_request_parts(partes: &mut Parts, e: &Estado) -> Result<Self, Falha> {
        let ligado = Ligado::from_request_parts(partes, e).await?;
        if ligado.quem().ler { Ok(Leitor(ligado)) } else { Err(sem_permissao()) }
    }
}

/// Um pedido de gravar: há banco, há login e o token confere.
struct Escrita {
    banco: Banco,
    casa: Arc<Casa>,
    quem: Quem,
    publicador: Arc<Publicador>,
    /// Para falar com os outros sistemas da Alfa, e abrir a chave de cada um.
    contrato: Arc<Contrato>,
    chaveiro: Arc<Chaveiro>,
    mp: Arc<MercadoPago>,
}

impl FromRequestParts<Estado> for Escrita {
    type Rejection = Falha;

    async fn from_request_parts(partes: &mut Parts, e: &Estado) -> Result<Self, Falha> {
        let Fonte::Banco { banco, casa, contrato, chaveiro, mp, .. } = &e.fonte else { return Err(Falha::Demo) };
        let ligado = Ligado::from_request_parts(partes, e).await?;
        let token = partes.headers.get("x-csrf-token").and_then(|v| v.to_str().ok()).unwrap_or_default();
        if !iguais(token, &ligado.sessao.token) {
            return Err(Falha::Token);
        }
        Ok(Escrita {
            banco: banco.clone(),
            casa: casa.clone(),
            quem: ligado.sessao.quem,
            publicador: e.publicador.clone(),
            contrato: contrato.clone(),
            chaveiro: chaveiro.clone(),
            mp: mp.clone(),
        })
    }
}

impl Escrita {
    fn exige(&self, pode: impl Fn(&Quem) -> bool) -> Result<(), Falha> {
        if pode(&self.quem) { Ok(()) } else { Err(sem_permissao()) }
    }

    async fn acao(&self) -> Result<Acao, Falha> {
        Ok(Acao::nova(&self.banco, self.quem.clone(), self.casa.clone()).await?)
    }

    async fn tocar_sinos(&self) {
        if let Err(e) = self.publicador.atualizar_sinos(&self.banco).await {
            eprintln!("quadro: não leu os avisos ({e})");
        }
    }

    async fn tocar_agenda(&self) {
        if let Err(e) = self.publicador.atualizar_agenda(&self.banco).await {
            eprintln!("quadro: não leu a agenda ({e})");
        }
    }

    /// Confirma no banco e só responde depois de o quadro de todo mundo já ter mudado.
    async fn valer(&self, acao: Acao) -> Result<(), Falha> {
        acao.valer().await?;
        if let Err(e) = self.publicador.atualizar(&self.banco).await {
            // Já está gravado: o aviso atrasado sai pela vigia, um segundo depois.
            eprintln!("quadro: gravou, mas não releu ({e})");
        }
        // Excluir ou criar tarefa também mexe na Agenda: solta ou prende o compromisso.
        tokio::join!(self.tocar_sinos(), self.tocar_agenda());
        Ok(())
    }
}

fn aviso(texto: impl Into<String>) -> Json<Value> {
    Json(json!({ "aviso": texto.into() }))
}

fn feito() -> Json<Value> {
    Json(json!({}))
}

// ---- rotas ----------------------------------------------------------------------------------

pub fn rotas(estado: Estado) -> Router {
    let mut rotas = Router::new()
        .route("/saude", get(|| async { "ok" }))
        .route("/api/quadro", get(quadro))
        .route("/api/quadro/ao-vivo", get(ao_vivo))
        .route("/api/quadro/posicionar", post(posicionar))
        .route("/api/arquivadas", get(arquivadas))
        .route("/api/historico", get(historico))
        .route("/api/busca", get(busca))
        .route("/api/parecidas", get(parecidas))
        .route("/api/tarefas", post(criar).layer(DefaultBodyLimit::max(40 << 20)))
        .route("/api/tarefas/{id}", get(detalhe).put(atualizar).delete(excluir))
        .route("/api/tarefas/{id}/parecidas", get(parecidas_desta))
        .route("/api/tarefas/{id}/pr-commits", get(pr_commits))
        .route("/api/tarefas/{id}/mover", post(mover).layer(DefaultBodyLimit::max(40 << 20)))
        .route("/api/tarefas/{id}/bloquear", post(bloquear))
        .route("/api/tarefas/{id}/veredito", post(veredito))
        .route("/api/tarefas/{id}/duplicada", post(duplicada))
        .route("/api/tarefas/{id}/arquivar", post(arquivar))
        .route("/api/tarefas/{id}/desarquivar", post(desarquivar))
        .route("/api/tarefas/{id}/itens", post(criar_item))
        .route("/api/tarefas/{id}/itens/ordenar", post(ordenar_itens))
        .route("/api/itens/{id}", put(mudar_item).delete(excluir_item))
        .route("/api/tarefas/{id}/anexos", post(anexar).layer(DefaultBodyLimit::max(40 << 20)))
        .route("/api/anexos/{id}", get(ver_anexo).delete(excluir_anexo))
        .route("/api/conversas", get(conversas))
        .route("/api/conversas/lidas", post(tudo_lido))
        .route("/api/conversas/{id}", get(conversa).post(enviar))
        .route("/api/conversas/{id}/pessoas", post(chamar))
        .route("/api/mensagens/{id}", put(corrigir).delete(apagar))
        .route("/api/avisos/lidos", post(avisos_lidos))
        .route("/api/avisos/{id}/lido", post(aviso_lido))
        .route("/api/som", post(som))
        .route("/api/espera/aviso", post(espera_aviso))
        .route("/api/espera/visto", post(espera_visto))
        .route("/api/compromissos/{id}", get(compromisso))
        .route("/api/agenda", get(agenda))
        .route("/api/agenda/porta", get(porta_da_agenda))
        .route("/api/agenda/compromissos", post(marcar))
        .route("/api/agenda/compromissos/{id}", put(remarcar).delete(desmarcar))
        .route("/api/agenda/tarefas/{id}/prazo", post(remarcar_prazo))
        .route("/api/monitor/porta", get(porta_do_monitor))
        .route("/api/monitor/geral", get(monitor_geral))
        .route("/api/monitor/acesso", get(monitor_acesso))
        .route("/api/monitor/servidores/{slug}", get(monitor_servidor))
        .route("/api/monitor/clientes", get(monitor_clientes))
        .route("/api/monitor/clientes/{id}", get(monitor_cliente))
        .route("/api/monitor/incidentes", get(monitor_incidentes))
        .route("/api/monitor/alertas", get(monitor_alertas))
        .route("/api/monitor/relatorio", get(monitor_relatorio))
        .route("/api/monitor/relatorio/exportar", get(monitor_exportar))
        .route("/api/manutencao/porta", get(porta_da_manutencao))
        .route("/api/manutencao/erros", get(erros_do_vigia))
        .route("/api/manutencao/erros/{id}/ignorar", post(ignorar_erro))
        .route("/api/manutencao/ignorados", post(ignorar))
        .route("/api/manutencao/ignorados/{id}", delete(deixar_de_ignorar))
        .route("/api/manutencao/atualizacoes", get(atualizacoes))
        .route("/api/manutencao/programadas", get(programadas))
        .route("/api/funil", get(o_funil).post(criar_lead))
        .route("/api/funil/porta", get(porta_do_funil))
        .route("/api/funil/{id}", get(historia_do_lead).put(mudar_lead).delete(excluir_lead))
        .route("/api/funil/{id}/mover", post(mover_lead))
        .route("/api/funil/{id}/comentarios", post(comentar_lead))
        .route("/api/funil/{id}/anexos", post(anexar_ao_lead).layer(DefaultBodyLimit::max(40 << 20)))
        .route("/api/funil/anexos/{id}", get(ver_anexo_do_lead).delete(excluir_anexo_do_lead))
        .route("/api/carteira", get(carteira))
        .route("/api/revendas/porta", get(porta_das_revendas))
        .route("/api/revendas", post(criar_revenda))
        .route("/api/revendas/{id}", put(mudar_revenda).delete(excluir_revenda))
        .route("/api/revendas/{id}/provisionar", post(provisionar_revenda))
        .route("/api/clientes/porta", get(porta_dos_clientes))
        .route("/api/clientes", post(criar_cliente))
        .route("/api/clientes/{id}", get(ficha_do_cliente).put(mudar_cliente).delete(excluir_cliente))
        .route("/api/clientes/{id}/sistemas/{sistema}", put(trocar_sistema))
        .route("/api/clientes/{id}/licencas/{sistema}", post(operar_licenca))
        .route("/api/produtos", get(catalogo).post(criar_produto))
        .route("/api/produtos/porta", get(porta_dos_produtos))
        .route("/api/produtos/{id}", put(mudar_produto))
        .route("/api/produtos/{id}/historico", get(historico_do_produto))
        .route("/api/produtos/{id}/icone", put(trocar_icone).delete(tirar_icone))
        .route("/api/produtos/{id}/precos", post(criar_preco))
        .route("/api/produtos/{id}/precos/{preco}", delete(excluir_preco))
        .route("/api/faturamento", get(faturamento).post(gerar_faturamento))
        .route("/api/faturamento/porta", get(porta_do_faturamento))
        .route("/api/faturamento/planilha", get(planilha_do_faturamento))
        .route("/api/projetos", get(os_projetos))
        .route("/api/projetos/porta", get(porta_dos_projetos))
        .route("/api/projetos/{id}", get(historia_do_projeto))
        .route("/api/caixa", get(o_caixa))
        .route("/api/caixa/porta", get(porta_do_caixa))
        .route("/api/caixa/contas", post(criar_conta))
        .route("/api/caixa/contas/{id}", get(ficha_da_conta).put(mudar_conta).delete(excluir_conta))
        .route("/api/caixa/contas/{id}/acertar", post(acertar_saldo))
        .route("/api/caixa/acertos/{id}", delete(desfazer_acerto))
        .route("/api/cobranca-revendas", get(os_boletos))
        .route("/api/cobranca-revendas/porta", get(porta_dos_boletos))
        .route("/api/cobranca-revendas/{id}", put(mudar_cobranca_da_revenda))
        .route("/api/cobranca-revendas/{id}/precos/{sistema}", put(mudar_preco_por_cliente))
        .route("/api/cobranca-revendas/{id}/clientes/{cliente}", put(cobrar_cliente))
        .route("/api/cobranca-revendas/boletos/{id}/emitir", post(emitir_boleto))
        .route("/api/cobranca-revendas/boletos/{id}/conferir", post(conferir_boleto))
        .route("/api/despesas", get(as_despesas).post(criar_despesa))
        .route("/api/despesas/porta", get(porta_das_despesas))
        .route("/api/despesas/listas", get(listas_da_despesa))
        .route("/api/despesas/baixar", post(pagar_despesas))
        .route("/api/despesas/lancar", post(lancar_recorrentes))
        .route("/api/despesas/recorrentes", post(criar_recorrente))
        .route("/api/despesas/recorrentes/{id}", get(ficha_da_recorrente).put(mudar_recorrente).delete(excluir_recorrente))
        .route("/api/despesas/{id}", get(ficha_da_despesa).put(mudar_despesa).delete(excluir_despesa))
        .route("/api/despesas/{id}/baixar", post(pagar_despesa))
        .route("/api/despesas/{id}/desfazer", post(desfazer_pagamento))
        .route("/api/despesas/{id}/cancelar", post(cancelar_despesa))
        .route("/api/despesas/{id}/reabrir", post(reabrir_despesa))
        .route("/api/despesas/{id}/anexos", post(anexar_a_despesa).layer(DefaultBodyLimit::max(40 << 20)))
        .route("/api/despesas/anexos/{id}", get(ver_anexo_da_despesa).delete(excluir_anexo_da_despesa))
        .route("/api/receitas", get(as_receitas).post(criar_receita))
        .route("/api/receitas/porta", get(porta_das_receitas))
        .route("/api/receitas/listas", get(listas_da_receita))
        .route("/api/receitas/baixar", post(baixar_receitas))
        .route("/api/receitas/{id}", get(ficha_da_receita).put(mudar_receita).delete(excluir_receita))
        .route("/api/receitas/{id}/baixar", post(baixar_receita))
        .route("/api/receitas/{id}/desfazer", post(desfazer_recebimento))
        .route("/api/receitas/{id}/cancelar", post(cancelar_receita))
        .route("/api/receitas/{id}/reabrir", post(reabrir_receita))
        .route("/api/receitas/{id}/anexos", post(anexar_a_receita).layer(DefaultBodyLimit::max(40 << 20)))
        .route("/api/receitas/anexos/{id}", get(ver_anexo_da_receita).delete(excluir_anexo_da_receita))
        .route("/marcas/{slug}", get(marca));
    if matches!(estado.fonte, Fonte::Demo(_)) {
        rotas = rotas.route("/demo/simular", post(simular));
    }
    let fixo = |nome: &'static str, valor: &'static str| {
        SetResponseHeaderLayer::if_not_present(
            header::HeaderName::from_static(nome),
            HeaderValue::from_static(valor),
        )
    };
    // Só carrega e só envia para cá. As exceções: o "Sair", que é um formulário do AlfaMatriz, e as duas
    // consultas públicas que preenchem o cadastro do cliente pelo CEP e pelo CNPJ.
    let casa = if let Fonte::Banco { casa, .. } = &estado.fonte { casa.url.as_str() } else { "" };
    let politica = format!(
        "default-src 'self'; connect-src 'self' https://viacep.com.br https://brasilapi.com.br; form-action 'self' {casa}; base-uri 'self'; object-src 'none'; \
         frame-ancestors 'none'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; \
         img-src 'self' data: blob:"
    );
    let politica = HeaderValue::from_str(&politica).expect("o endereço do AlfaMatriz tem um caractere inválido");
    // A compressão não toca no ao vivo: juntar bytes para comprimir atrasaria o aviso.
    rotas
        .fallback(tela)
        .layer(axum::middleware::from_fn(ate_o_fim))
        .layer(CompressionLayer::new())
        .layer(fixo("x-content-type-options", "nosniff"))
        .layer(fixo("x-frame-options", "SAMEORIGIN"))
        .layer(fixo("referrer-policy", "same-origin"))
        .layer(fixo("permissions-policy", "camera=(), microphone=(), geolocation=()"))
        .layer(SetResponseHeaderLayer::if_not_present(header::CONTENT_SECURITY_POLICY, politica))
        .with_state(estado)
}

/// Quem fecha ou recarrega a página larga o pedido no meio, e largar uma leitura no meio deixa a
/// conexão do banco presa: presas as doze, ninguém mais lê. Aqui o pedido começado vai até o fim.
async fn ate_o_fim(pedido: axum::extract::Request, segue: axum::middleware::Next) -> Response {
    tokio::spawn(segue.run(pedido)).await.unwrap_or_else(|e| {
        eprintln!("quadro: {e}");
        StatusCode::INTERNAL_SERVER_ERROR.into_response()
    })
}

// ---- o quadro -------------------------------------------------------------------------------

/// O quadro inteiro, na primeira visita.
#[derive(Serialize)]
struct Completo<'a> {
    versao: &'a str,
    agora: Instante,
    demo: bool,
    eu: &'a Quem,
    /// Vai de volta em todo pedido de gravar.
    token: &'a str,
    /// O AlfaMatriz em volta: menu, login e sair.
    casa: &'a str,
    /// Na demonstração não há AlfaMatriz em volta.
    menu: Option<Menu>,
    /// Quanto tempo parada a sessão aguenta. Sem isso, não expira.
    minutos: Option<i64>,
    vira_compromisso: bool,
    etapas: Vec<EtapaNaTela>,
    fluxos: BTreeMap<Tipo, BTreeMap<Etapa, &'static [Etapa]>>,
    motivos_do_arquivo: [(&'static str, &'static str); 3],
    pessoas: &'a [Pessoa],
    sistemas: &'a [Sistema],
    tarefas: Vec<&'a Tarefa>,
    ordem: &'a BTreeMap<Etapa, Vec<Id>>,
    hoje: u32,
}

fn completo(q: &Quadro, fonte: &Fonte, s: &Sessao) -> String {
    let (demo, casa, minutos) = match fonte {
        Fonte::Demo(_) => (true, "", None),
        Fonte::Banco { chaveiro, .. } => {
            (false, chaveiro.url.as_str(), (!s.quem.exibicao).then_some(chaveiro.minutos))
        }
    };
    // Quem não lê tarefas entra pelas outras telas: recebe a casa, sem o quadro.
    let ordem = BTreeMap::new();
    serde_json::to_string(&Completo {
        versao: &q.versao,
        agora: Utc::now().timestamp(),
        demo,
        eu: &s.quem,
        token: &s.token,
        casa,
        menu: (!demo).then(|| moldura::menu(&s.quem)),
        minutos,
        vira_compromisso: s.quem.vira_compromisso(),
        etapas: etapas(),
        fluxos: regras::tabela(),
        motivos_do_arquivo: MOTIVOS_DO_ARQUIVO,
        pessoas: &q.pessoas,
        sistemas: &q.sistemas,
        tarefas: if s.quem.ler { q.tarefas.values().collect() } else { vec![] },
        ordem: if s.quem.ler { &q.ordem } else { &ordem },
        hoje: if s.quem.ler { q.hoje } else { 0 },
    })
    .expect("o quadro sempre vira JSON")
}

async fn quadro(State(e): State<Estado>, l: Ligado) -> impl IntoResponse {
    (
        [(header::CONTENT_TYPE, "application/json"), (header::CACHE_CONTROL, "no-store")],
        completo(&e.publicador.atual(), &e.fonte, &l.sessao),
    )
}

#[derive(Deserialize)]
struct Desde {
    #[serde(default)]
    desde: String,
}

/// Fica aberta e manda só a diferença a cada mudança.
///
/// `desde` é a versão que a tela já tem; ao religar, o navegador manda no lugar dela o
/// `Last-Event-ID`. Versão que não é a atual recebe o quadro inteiro, e nunca um remendo.
async fn ao_vivo(
    State(e): State<Estado>,
    Query(q): Query<Desde>,
    cabecalhos: HeaderMap,
    l: Ligado,
) -> impl IntoResponse {
    let tem = cabecalhos
        .get("last-event-id")
        .and_then(|v| v.to_str().ok())
        .map_or(q.desde, str::to_owned);
    let (tx, rx) = tokio::sync::mpsc::channel::<Result<Event, Infallible>>(8);
    tokio::spawn(transmitir(e, tem, l.sessao, tx));
    // O nginx guarda a resposta para mandar em blocos; este cabeçalho pede que não.
    (
        [("x-accel-buffering", "no")],
        Sse::new(ReceiverStream::new(rx)).keep_alive(KeepAlive::new().interval(Duration::from_secs(15))),
    )
}

async fn transmitir(
    e: Estado,
    tem: String,
    mut sessao: Sessao,
    tx: tokio::sync::mpsc::Sender<Result<Event, Infallible>>,
) {
    let mut rx = e.publicador.assinar();
    let mut ultimo = rx.borrow_and_update().clone();
    if ultimo.versao != tem {
        let tudo = Event::default().event("quadro").id(&ultimo.versao).data(completo(&ultimo, &e.fonte, &sessao));
        if tx.send(Ok(tudo)).await.is_err() {
            return;
        }
    }
    // O sino é de cada pessoa: vem à parte do quadro, e o primeiro vai assim que ela liga.
    let mut sinos = e.publicador.assinar_sinos();
    let mut meu = None;
    if !mandar_sino(&e, &sessao, &tx).await {
        return;
    }
    let mut agendas = e.publicador.assinar_agenda();
    if !mandar_agenda(&e, &sessao, &tx).await {
        return;
    }
    let mut alertas = e.publicador.assinar_monitor();
    let mut manutencoes = e.publicador.assinar_manutencao();
    let mut funis = e.publicador.assinar_funil();
    let mut carteiras = e.publicador.assinar_carteira();
    let mut catalogos = e.publicador.assinar_produtos();
    let mut faturamentos = e.publicador.assinar_faturamento();
    let mut recebimentos = e.publicador.assinar_receitas();
    let mut pagamentos = e.publicador.assinar_despesas();
    let mut caixas = e.publicador.assinar_caixa();
    let mut cobrados = e.publicador.assinar_boletos();
    let mut ronda = tokio::time::interval(Duration::from_secs(20));
    ronda.tick().await;
    loop {
        tokio::select! {
            () = tx.closed() => return,
            mudou = rx.changed() => {
                if mudou.is_err() {
                    return;
                }
                let novo = rx.borrow_and_update().clone();
                if !sessao.quem.ler {
                    ultimo = novo;
                    continue;
                }
                let mudanca = Mudanca::entre(&ultimo, &novo, Utc::now().timestamp());
                let dados = serde_json::to_string(&mudanca).expect("a mudança sempre vira JSON");
                if tx.send(Ok(Event::default().event("mudou").id(&novo.versao).data(dados))).await.is_err() {
                    return;
                }
                ultimo = novo;
            }
            _ = sinos.changed() => {
                let novo = sinos.borrow_and_update().get(&sessao.quem.id).copied().unwrap_or_default();
                if meu.replace(novo) != Some(novo) && !mandar_sino(&e, &sessao, &tx).await {
                    return;
                }
            }
            _ = agendas.changed() => {
                let marca = agendas.borrow_and_update().clone();
                if sessao.quem.agenda.ler && tx.send(Ok(Event::default().event("agenda").data(marca))).await.is_err() {
                    return;
                }
            }
            // Só o sinal: quem está no Monitor busca o retrato novo. O número vai junto porque
            // o navegador joga fora evento sem conteúdo.
            _ = alertas.changed() => {
                let ultimo = alertas.borrow_and_update().unwrap_or_default().to_string();
                if sessao.quem.monitor.ler && tx.send(Ok(Event::default().event("monitor").data(ultimo))).await.is_err() {
                    return;
                }
            }
            _ = manutencoes.changed() => {
                let marca = manutencoes.borrow_and_update().clone().unwrap_or_default();
                if sessao.quem.manutencao.ler && tx.send(Ok(Event::default().event("manutencao").data(marca))).await.is_err() {
                    return;
                }
            }
            _ = funis.changed() => {
                let marca = funis.borrow_and_update().clone().unwrap_or_default();
                if sessao.quem.funil.ler && tx.send(Ok(Event::default().event("funil").data(marca))).await.is_err() {
                    return;
                }
            }
            _ = carteiras.changed() => {
                let marca = carteiras.borrow_and_update().clone().unwrap_or_default();
                if sessao.quem.ve_a_carteira() && tx.send(Ok(Event::default().event("carteira").data(marca))).await.is_err() {
                    return;
                }
            }
            _ = catalogos.changed() => {
                let marca = catalogos.borrow_and_update().clone().unwrap_or_default();
                if sessao.quem.produtos.ler && tx.send(Ok(Event::default().event("produtos").data(marca))).await.is_err() {
                    return;
                }
            }
            _ = faturamentos.changed() => {
                let marca = faturamentos.borrow_and_update().clone().unwrap_or_default();
                if sessao.quem.faturamento.ler && tx.send(Ok(Event::default().event("faturamento").data(marca))).await.is_err() {
                    return;
                }
            }
            _ = pagamentos.changed() => {
                let marca = pagamentos.borrow_and_update().clone().unwrap_or_default();
                if sessao.quem.despesas.ler && tx.send(Ok(Event::default().event("despesas").data(marca))).await.is_err() {
                    return;
                }
            }
            _ = caixas.changed() => {
                let marca = caixas.borrow_and_update().clone().unwrap_or_default();
                if sessao.quem.caixa.ler && tx.send(Ok(Event::default().event("caixa").data(marca))).await.is_err() {
                    return;
                }
            }
            _ = cobrados.changed() => {
                let marca = cobrados.borrow_and_update().clone().unwrap_or_default();
                if sessao.quem.boletos.ler && tx.send(Ok(Event::default().event("cobranca-revendas").data(marca))).await.is_err() {
                    return;
                }
            }
            _ = recebimentos.changed() => {
                let marca = recebimentos.borrow_and_update().clone().unwrap_or_default();
                if sessao.quem.receitas.ler && tx.send(Ok(Event::default().event("receitas").data(marca))).await.is_err() {
                    return;
                }
            }
            // A conexão dura horas: quem saiu, foi desativado ou perdeu a permissão não
            // pode continuar recebendo.
            _ = ronda.tick() => {
                let Fonte::Banco { banco, chaveiro, .. } = &e.fonte else { continue };
                let q = &sessao.quem;
                match chaveiro.pela_sessao(banco.pool(), sessao.id.clone(), q.ip.clone(), q.agente.clone()).await {
                    Ok(Some(s)) if s.quem.entra() => {
                        if s.quem != sessao.quem || s.token != sessao.token {
                            sessao = s;
                            let tudo = completo(&ultimo, &e.fonte, &sessao);
                            let evento = Event::default().event("quadro").id(&ultimo.versao).data(tudo);
                            if tx.send(Ok(evento)).await.is_err()
                                || !mandar_sino(&e, &sessao, &tx).await
                                || !mandar_agenda(&e, &sessao, &tx).await
                            {
                                return;
                            }
                        }
                    }
                    Ok(_) => {
                        let _ = tx.send(Ok(Event::default().event("sair").data(format!("{}/login", chaveiro.url)))).await;
                        return;
                    }
                    Err(erro) => eprintln!("quadro: não conferiu a sessão ({erro})"),
                }
            }
        }
    }
}

/// Devolve se a tela ainda está ligada. Banco fora do ar não desliga ninguém.
async fn mandar_sino(e: &Estado, s: &Sessao, tx: &tokio::sync::mpsc::Sender<Result<Event, Infallible>>) -> bool {
    let Fonte::Banco { banco, .. } = &e.fonte else { return true };
    if s.quem.exibicao {
        return true;
    }
    match banco.sino(&s.quem).await {
        Ok(sino) => {
            let dados = serde_json::to_string(&sino).expect("o sino sempre vira JSON");
            tx.send(Ok(Event::default().event("sino").data(dados))).await.is_ok()
        }
        Err(erro) => {
            eprintln!("quadro: não leu os avisos ({erro})");
            true
        }
    }
}

/// Quem religa depois de uma queda descobre aqui se a Agenda que tem na tela ainda vale.
async fn mandar_agenda(e: &Estado, s: &Sessao, tx: &tokio::sync::mpsc::Sender<Result<Event, Infallible>>) -> bool {
    let Fonte::Banco { banco, .. } = &e.fonte else { return true };
    if !s.quem.agenda.ler {
        return true;
    }
    // Pelo canal, e não direto do banco: sem ninguém olhando ele parou no tempo, e uma mudança
    // que voltasse a Agenda ao que ele lembra passaria por "nada mudou".
    if let Err(erro) = e.publicador.atualizar_agenda(banco).await {
        eprintln!("quadro: não leu a agenda ({erro})");
        return true;
    }
    let marca = e.publicador.assinar_agenda().borrow().clone();
    tx.send(Ok(Event::default().event("agenda").data(marca))).await.is_ok()
}

async fn arquivadas(State(e): State<Estado>, _l: Leitor) -> Resposta {
    Ok(Json(match &e.fonte {
        Fonte::Demo(_) => json!([]),
        Fonte::Banco { banco, .. } => json!(banco.arquivadas().await?),
    }))
}

async fn historico(State(e): State<Estado>, _l: Leitor, Query(f): Query<FiltroDoHistorico>) -> Resposta {
    Ok(Json(match &e.fonte {
        Fonte::Demo(_) => json!({ "tarefas": [], "total": 0, "geral": 0, "pagina": 1, "paginas": 1 }),
        Fonte::Banco { banco, .. } => json!(banco.historico(&f).await?),
    }))
}

async fn detalhe(State(e): State<Estado>, l: Leitor, Path(id): Path<Id>) -> Resposta<Response> {
    let achado = match &e.fonte {
        Fonte::Demo(d) => d.detalhe(id, &e.publicador.atual()),
        Fonte::Banco { banco, .. } => banco.detalhe(id, l.quem()).await?,
    };
    Ok(Json(achado.ok_or(Erro::NaoAchou("Esta tarefa não existe mais."))?).into_response())
}

#[derive(Deserialize)]
struct Busca {
    #[serde(default)]
    q: String,
    #[serde(default)]
    arquivadas: bool,
}

async fn busca(State(e): State<Estado>, _l: Leitor, Query(b): Query<Busca>) -> Resposta<Json<Vec<Achado>>> {
    let termo: String = b.q.trim().chars().take(200).collect();
    if termo.is_empty() {
        return Ok(Json(vec![]));
    }
    let recorte = if b.arquivadas { Recorte::Arquivadas } else { Recorte::Quadro };
    Ok(Json(match &e.fonte {
        Fonte::Demo(d) => d.buscar(&termo),
        Fonte::Banco { banco, .. } => banco.buscar(&termo, &recorte).await?,
    }))
}

#[derive(Deserialize)]
struct Rascunho {
    #[serde(default)]
    titulo: String,
    #[serde(default)]
    resumo: String,
    sistema: Option<Id>,
}

async fn parecidas(State(e): State<Estado>, _l: Leitor, Query(r): Query<Rascunho>) -> Resposta {
    let Fonte::Banco { banco, .. } = &e.fonte else { return Ok(Json(json!([]))) };
    Ok(Json(json!(banco.parecidas(&r.titulo, &r.resumo, r.sistema, None).await?)))
}

async fn parecidas_desta(State(e): State<Estado>, _l: Leitor, Path(id): Path<Id>) -> Resposta {
    let Fonte::Banco { banco, .. } = &e.fonte else { return Ok(Json(json!([]))) };
    let linha = sqlx::query("SELECT titulo, resumo, sistema_id FROM tarefas WHERE id = ? AND deleted_at IS NULL")
        .bind(id)
        .fetch_optional(banco.pool())
        .await?
        .ok_or(Erro::NaoAchou("Esta tarefa não existe mais."))?;
    let titulo: String = linha.try_get("titulo")?;
    let resumo: Option<String> = linha.try_get("resumo")?;
    let lista = banco.parecidas(&titulo, &resumo.unwrap_or_default(), linha.try_get("sistema_id")?, Some(id)).await?;
    Ok(Json(json!(lista)))
}

async fn pr_commits(State(e): State<Estado>, _l: Leitor, Path(id): Path<Id>) -> Resposta {
    let Fonte::Banco { banco, .. } = &e.fonte else { return Ok(Json(json!({ "texto": "" }))) };
    Ok(Json(json!({ "texto": banco.sugestao_de_pr(id).await? })))
}

// ---- gravar ---------------------------------------------------------------------------------

/// O formulário com arquivos: `dados` é o JSON, `anexos` são os arquivos.
async fn formulario<T: DeserializeOwned>(mut m: Multipart) -> Result<(T, Vec<Recebido>), Falha> {
    let quebrou = |_| Falha::Acao(Erro::Regra("O envio chegou incompleto. Tente de novo.".into()));
    let mut dados: Option<T> = None;
    let mut arquivos = vec![];
    while let Some(campo) = m.next_field().await.map_err(quebrou)? {
        match campo.name() {
            Some("dados") => {
                let texto = campo.text().await.map_err(quebrou)?;
                dados = Some(serde_json::from_str(&texto).map_err(|_| Erro::Regra("Dados inválidos.".into()))?);
            }
            Some("anexos") if arquivos.len() <= anexos::POR_VEZ => {
                let nome = campo.file_name().unwrap_or_default().to_owned();
                let bytes = campo.bytes().await.map_err(quebrou)?.to_vec();
                arquivos.push(Recebido { nome, bytes });
            }
            _ => {}
        }
    }
    Ok((dados.ok_or(Erro::Regra("Faltaram os dados.".into()))?, arquivos))
}

async fn criar(w: Escrita, corpo: Multipart) -> Resposta {
    w.exige(|q| q.incluir)?;
    let (nova, arquivos) = formulario::<Nova>(corpo).await?;
    anexos::conferir(&arquivos, false, Dono::Tarefa)?;
    let mut a = w.acao().await?;
    let Some(id) = a.criar(nova).await? else { return Ok(aviso("Tarefa criada.")) };
    let prontos = anexos::gravar(&w.casa.pasta, arquivos, Dono::Tarefa).await?;
    if let Err(e) = guardar(&w, a, id, &prontos, false).await {
        anexos::apagar_prontos(&w.casa.pasta, &prontos).await;
        return Err(e);
    }
    Ok(Json(json!({ "aviso": "Tarefa criada.", "id": id })))
}

async fn guardar(
    w: &Escrita,
    mut a: Acao,
    id: Id,
    prontos: &[crate::acoes::ArquivoPronto],
    devolucao: bool,
) -> Result<(), Falha> {
    if !prontos.is_empty() {
        let ids = a.anexar(id, prontos).await?;
        if devolucao {
            a.ligar_ao_retorno(id, &ids).await?;
        }
    }
    w.valer(a).await
}

async fn atualizar(w: Escrita, Path(id): Path<Id>, Json(c): Json<Campo>) -> Resposta {
    w.exige(|q| q.editar)?;
    let mut a = w.acao().await?;
    let etapa = a.atualizar(id, c).await?;
    w.valer(a).await?;
    Ok(etapa.map_or_else(feito, |e| aviso(format!("Movida para {}.", e.rotulo()))))
}

async fn mover(w: Escrita, Path(id): Path<Id>, corpo: Multipart) -> Resposta {
    w.exige(|q| q.editar)?;
    let (m, arquivos) = formulario::<Movimento>(corpo).await?;
    anexos::conferir(&arquivos, true, Dono::Tarefa)?;
    let mut a = w.acao().await?;
    a.mover(id, m).await?;
    let prontos = anexos::gravar(&w.casa.pasta, arquivos, Dono::Tarefa).await?;
    if let Err(e) = guardar(&w, a, id, &prontos, true).await {
        anexos::apagar_prontos(&w.casa.pasta, &prontos).await;
        return Err(e);
    }
    Ok(feito())
}

#[derive(Deserialize)]
struct Posicoes {
    #[serde(default)]
    etapa: String,
    ordem: Vec<Id>,
}

async fn posicionar(w: Escrita, Json(p): Json<Posicoes>) -> Resposta {
    w.exige(|q| q.editar)?;
    let mut a = w.acao().await?;
    a.posicionar(&p.etapa, &p.ordem).await?;
    w.valer(a).await?;
    Ok(feito())
}

#[derive(Deserialize, Default)]
#[serde(default)]
struct Texto {
    texto: Option<String>,
    motivo: Option<String>,
    nota: Option<String>,
    original: String,
    aprovado: Option<bool>,
    feito: Option<bool>,
    ligado: Option<bool>,
    para: Option<Id>,
    pessoa: Id,
}

async fn bloquear(w: Escrita, Path(id): Path<Id>, Json(t): Json<Texto>) -> Resposta {
    w.exige(|q| q.editar)?;
    let mut a = w.acao().await?;
    let ficou = a.bloquear(id, t.motivo).await?;
    w.valer(a).await?;
    Ok(aviso(if ficou { "Tarefa bloqueada." } else { "Tarefa destravada." }))
}

async fn veredito(w: Escrita, Path(id): Path<Id>, Json(t): Json<Texto>) -> Resposta {
    w.exige(|q| q.editar)?;
    let Some(aprovado) = t.aprovado else { return regra("Diga se aprovou ou reprovou.")? };
    let mut a = w.acao().await?;
    let etapa = a.veredito(id, aprovado, t.nota).await?;
    w.valer(a).await?;
    Ok(aviso(if etapa == Etapa::EmProducao { "Validação em produção registrada." } else { "Teste do staging registrado." }))
}

async fn duplicada(w: Escrita, Path(id): Path<Id>, Json(t): Json<Texto>) -> Resposta {
    w.exige(|q| q.editar)?;
    let mut a = w.acao().await?;
    let original = a.duplicada(id, &t.original).await?;
    w.valer(a).await?;
    Ok(aviso(format!("Tarefa cancelada como duplicada de {original}.")))
}

async fn arquivar(w: Escrita, Path(id): Path<Id>, Json(t): Json<Texto>) -> Resposta {
    w.exige(|q| q.editar)?;
    let mut a = w.acao().await?;
    a.arquivar(id, t.motivo, t.nota).await?;
    w.valer(a).await?;
    Ok(aviso("Tarefa arquivada."))
}

async fn desarquivar(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.editar)?;
    let mut a = w.acao().await?;
    let etapa = a.desarquivar(id).await?;
    w.valer(a).await?;
    Ok(aviso(format!("Tarefa desarquivada: voltou para {}.", etapa.rotulo())))
}

async fn excluir(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.excluir)?;
    let mut a = w.acao().await?;
    let caminhos = a.excluir(id).await?;
    w.valer(a).await?;
    anexos::apagar(&w.casa.pasta, &caminhos).await;
    Ok(aviso("Tarefa excluída."))
}

async fn criar_item(w: Escrita, Path(id): Path<Id>, Json(t): Json<Texto>) -> Resposta {
    w.exige(|q| q.incluir)?;
    let mut a = w.acao().await?;
    let item = a.criar_item(id, t.texto).await?;
    w.valer(a).await?;
    Ok(Json(json!({ "id": item })))
}

async fn mudar_item(w: Escrita, Path(id): Path<Id>, Json(t): Json<Texto>) -> Resposta {
    w.exige(|q| q.editar)?;
    let mut a = w.acao().await?;
    a.mudar_item(id, t.texto, t.feito).await?;
    w.valer(a).await?;
    Ok(feito())
}

async fn excluir_item(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.excluir)?;
    let mut a = w.acao().await?;
    a.excluir_item(id).await?;
    w.valer(a).await?;
    Ok(feito())
}

async fn ordenar_itens(w: Escrita, Path(id): Path<Id>, Json(p): Json<Posicoes>) -> Resposta {
    w.exige(|q| q.editar)?;
    let mut a = w.acao().await?;
    a.ordenar_itens(id, &p.ordem).await?;
    w.valer(a).await?;
    Ok(feito())
}

// ---- anexos ---------------------------------------------------------------------------------

async fn anexar(w: Escrita, Path(id): Path<Id>, corpo: Multipart) -> Resposta {
    w.exige(|q| q.incluir)?;
    let (_, arquivos) = formulario::<Value>(corpo).await?;
    if arquivos.is_empty() {
        return regra("Escolha um arquivo.")?;
    }
    anexos::conferir(&arquivos, false, Dono::Tarefa)?;
    let mut a = w.acao().await?;
    a.ficha(id).await?;
    let prontos = anexos::gravar(&w.casa.pasta, arquivos, Dono::Tarefa).await?;
    if let Err(e) = guardar(&w, a, id, &prontos, false).await {
        anexos::apagar_prontos(&w.casa.pasta, &prontos).await;
        return Err(e);
    }
    Ok(feito())
}

#[derive(Deserialize)]
struct Tamanho {
    #[serde(default)]
    min: u8,
}

async fn ver_anexo(State(e): State<Estado>, _l: Leitor, Path(id): Path<Id>, Query(t): Query<Tamanho>) -> Resposta<Response> {
    let sumiu = || Erro::NaoAchou("Anexo não encontrado no servidor.");
    let Fonte::Banco { banco, casa, .. } = &e.fonte else { return Err(sumiu().into()) };
    let l = sqlx::query(
        "SELECT a.caminho, a.caminho_miniatura, a.mime, a.nome_original FROM tarefa_anexos a
           JOIN tarefas t ON t.id = a.tarefa_id AND t.deleted_at IS NULL WHERE a.id = ?",
    )
    .bind(id)
    .fetch_optional(banco.pool())
    .await?
    .ok_or_else(sumiu)?;
    let mime: String = l.try_get::<Option<String>, _>("mime")?.unwrap_or_else(|| "application/octet-stream".into());
    let miniatura = l.try_get::<Option<String>, _>("caminho_miniatura")?.filter(|_| t.min == 1);
    let tipo = if miniatura.is_some() { "image/jpeg".to_owned() } else { mime.clone() };
    let caminho = miniatura.map_or_else(|| l.try_get("caminho"), Ok)?;
    let arquivo = anexos::dentro(&casa.pasta, &caminho).ok_or_else(sumiu)?;
    let bytes = tokio::fs::read(arquivo).await.map_err(|_| sumiu())?;
    Ok(entregar(bytes, tipo, &mime, l.try_get("nome_original")?))
}

/// O arquivo guardado, do jeito que o navegador pode receber sem executar nada.
fn entregar(bytes: Vec<u8>, tipo: String, mime: &str, nome: String) -> Response {
    // Só imagem abre na página; o resto baixa. SVG nunca entra, então nenhuma executa nada.
    let imagem = mime.starts_with("image/") && mime != "image/svg+xml";
    let nome: String = nome
        .chars()
        .map(|c| if c.is_ascii_graphic() && c != '"' && c != '\\' { c } else { '_' })
        .collect();
    let destino = format!("{}; filename=\"{nome}\"", if imagem { "inline" } else { "attachment" });
    (
        [
            (header::CONTENT_TYPE, tipo),
            (header::CONTENT_DISPOSITION, destino),
            (header::CACHE_CONTROL, "private, max-age=31536000, immutable".into()),
            (header::CONTENT_SECURITY_POLICY, "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'".into()),
        ],
        bytes,
    )
        .into_response()
}

async fn excluir_anexo(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.excluir)?;
    let mut a = w.acao().await?;
    let caminhos = a.excluir_anexo(id).await?;
    w.valer(a).await?;
    anexos::apagar(&w.casa.pasta, &caminhos).await;
    Ok(feito())
}

async fn marca(State(e): State<Estado>, _l: Ligado, Path(slug): Path<String>) -> Resposta<Response> {
    let sumiu = || Erro::NaoAchou("Este sistema não tem ícone enviado.");
    let Fonte::Banco { casa, .. } = &e.fonte else { return Err(sumiu().into()) };
    let arquivo = marca_enviada(&casa.pasta, &slug).ok_or_else(sumiu)?;
    let tipo = mime_guess::from_path(&arquivo).first_or_octet_stream();
    let bytes = tokio::fs::read(arquivo).await.map_err(|_| sumiu())?;
    Ok(([(header::CONTENT_TYPE, tipo.as_ref()), (header::CACHE_CONTROL, "private, max-age=300")], bytes).into_response())
}

// ---- conversas ------------------------------------------------------------------------------

async fn conversas(State(e): State<Estado>, l: Leitor) -> Resposta {
    let Fonte::Banco { banco, .. } = &e.fonte else { return Ok(Json(json!({ "conversas": [], "previas": {}, "som": false }))) };
    Ok(Json(json!(banco.conversas(l.quem()).await?)))
}

async fn tudo_lido(w: Escrita) -> Resposta {
    w.banco.marcar_tudo_lido(w.quem.id).await?;
    Ok(feito())
}

async fn conversa(State(e): State<Estado>, l: Leitor, Path(id): Path<Id>) -> Resposta {
    let Fonte::Banco { banco, .. } = &e.fonte else { return Err(Falha::Demo) };
    Ok(Json(json!(banco.conversa(id, l.quem()).await?)))
}

async fn enviar(w: Escrita, Path(id): Path<Id>, Json(t): Json<Texto>) -> Resposta {
    // Perguntar e responder pedem também editar: quem confere é a ação.
    w.exige(|q| q.incluir)?;
    let mut a = w.acao().await?;
    a.enviar_mensagem(id, t.texto, t.para).await?;
    w.valer(a).await?;
    Ok(feito())
}

async fn chamar(w: Escrita, Path(id): Path<Id>, Json(t): Json<Texto>) -> Resposta {
    w.exige(|q| q.incluir)?;
    let mut a = w.acao().await?;
    a.chamar_para_a_conversa(id, t.pessoa).await?;
    w.valer(a).await?;
    Ok(feito())
}

async fn corrigir(w: Escrita, Path(id): Path<Id>, Json(t): Json<Texto>) -> Resposta {
    w.exige(|q| q.editar)?;
    let mut a = w.acao().await?;
    let tarefa = a.corrigir_comentario(id, t.texto).await?;
    a.conversa_aberta(tarefa).await?;
    w.valer(a).await?;
    Ok(feito())
}

async fn apagar(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.excluir)?;
    let mut a = w.acao().await?;
    let tarefa = a.apagar_comentario(id).await?;
    a.conversa_aberta(tarefa).await?;
    w.valer(a).await?;
    Ok(feito())
}

// ---- o que espera você ----------------------------------------------------------------------

/// Diz se é hora de abrir o aviso sozinho e, se for, só volta a abrir daqui a duas horas.
async fn espera_aviso(w: Escrita) -> Resposta {
    let agora = registro::agora();
    if !w.quem.editar || w.quem.exibicao {
        return Ok(Json(json!({ "mostrar": false })));
    }
    let l = sqlx::query("SELECT espera_silenciada_ate IS NOT NULL AND espera_silenciada_ate > ? AS calado FROM users WHERE id = ?")
        .bind(agora)
        .bind(w.quem.id)
        .fetch_one(w.banco.pool())
        .await?;
    if l.try_get::<i64, _>("calado")? != 0 {
        return Ok(Json(json!({ "mostrar": false })));
    }
    silenciar(&w, agora + chrono::TimeDelta::hours(2)).await?;
    Ok(Json(json!({ "mostrar": true })))
}

async fn espera_visto(w: Escrita) -> Resposta {
    let fim_do_dia = registro::agora().date().and_hms_opt(23, 59, 59).unwrap_or_default();
    silenciar(&w, fim_do_dia).await?;
    Ok(feito())
}

async fn silenciar(w: &Escrita, ate: chrono::NaiveDateTime) -> Result<(), Falha> {
    preferencia(w, "espera_silenciada_ate", ate.into()).await
}

/// Guarda uma escolha da própria pessoa.
async fn preferencia(w: &Escrita, coluna: &'static str, valor: registro::Valor) -> Result<(), Falha> {
    let mut tx = w.banco.pool().begin().await?;
    registro::alterar(&mut tx, &w.quem, &PESSOA, w.quem.id, vec![(coluna, valor)]).await?;
    tx.commit().await?;
    Ok(())
}

async fn aviso_lido(w: Escrita, Path(id): Path<Id>) -> Resposta {
    dar_por_lido(w, Some(id)).await
}

async fn avisos_lidos(w: Escrita) -> Resposta {
    dar_por_lido(w, None).await
}

async fn dar_por_lido(w: Escrita, aviso: Option<Id>) -> Resposta {
    if !w.banco.dar_por_lido(w.quem.id, aviso).await? {
        return Err(Erro::NaoAchou("Este aviso não existe mais.").into());
    }
    // As outras abas da mesma pessoa também mudam.
    w.tocar_sinos().await;
    Ok(Json(json!(w.banco.sino(&w.quem).await?)))
}

/// Liga ou desliga o som dos avisos. É a mesma escolha do sino do AlfaMatriz.
async fn som(w: Escrita, Json(t): Json<Texto>) -> Resposta {
    let Some(ligado) = t.ligado else { return regra("Diga se liga ou desliga o som.")? };
    preferencia(&w, "aviso_sonoro", ligado.into()).await?;
    Ok(feito())
}

/// O compromisso da Agenda que vai virar tarefa: preenche o formulário.
async fn compromisso(State(e): State<Estado>, l: Leitor, Path(id): Path<Id>) -> Resposta {
    let nada = || Erro::NaoAchou("Este compromisso não existe ou já tem tarefa.");
    let Fonte::Banco { banco, .. } = &e.fonte else { return Err(nada().into()) };
    if !l.quem().vira_compromisso() {
        return Err(sem_permissao());
    }
    let c = sqlx::query("SELECT titulo, descricao, data FROM compromissos WHERE id = ? AND tarefa_id IS NULL")
        .bind(id)
        .fetch_optional(banco.pool())
        .await?
        .ok_or_else(nada)?;
    let resumo: String = c.try_get::<Option<String>, _>("descricao")?.unwrap_or_default().chars().take(500).collect();
    Ok(Json(json!({
        "compromisso": id,
        "titulo": c.try_get::<String, _>("titulo")?,
        "resumo": resumo,
        "prazo": c.try_get::<chrono::NaiveDate, _>("data")?,
    })))
}

// ---- a Agenda -------------------------------------------------------------------------------

fn ve_a_agenda(l: &Ligado) -> Result<(), Falha> {
    if l.quem().agenda.ler { Ok(()) } else { Err(sem_permissao()) }
}

/// Só diz se a pessoa entra: é o que o nginx pergunta antes de trazer alguém para cá.
async fn porta_da_agenda(l: Ligado) -> Resposta<StatusCode> {
    ve_a_agenda(&l)?;
    Ok(StatusCode::NO_CONTENT)
}

#[derive(Deserialize)]
struct Dias {
    de: chrono::NaiveDate,
    ate: chrono::NaiveDate,
}

async fn agenda(State(e): State<Estado>, l: Ligado, Query(d): Query<Dias>) -> Resposta<Json<Faixa>> {
    ve_a_agenda(&l)?;
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => demo.agenda(d.de, d.ate),
        Fonte::Banco { banco, .. } => banco.agenda(d.de, d.ate).await?,
    }))
}

async fn marcar(w: Escrita, Json(m): Json<Marcacao>) -> Resposta {
    w.exige(|q| q.agenda.incluir)?;
    let mut a = w.acao().await?;
    let (id, quando) = a.marcar(m).await?;
    w.valer(a).await?;
    Ok(Json(json!({ "aviso": format!("Compromisso marcado para {quando}."), "id": id })))
}

async fn remarcar(w: Escrita, Path(id): Path<Id>, Json(m): Json<Marcacao>) -> Resposta {
    w.exige(|q| q.agenda.editar)?;
    let mut a = w.acao().await?;
    a.remarcar(id, m).await?;
    w.valer(a).await?;
    Ok(aviso("Compromisso atualizado."))
}

async fn desmarcar(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.agenda.editar)?;
    let mut a = w.acao().await?;
    a.desmarcar(id).await?;
    w.valer(a).await?;
    Ok(aviso("Compromisso desmarcado."))
}

#[derive(Deserialize)]
struct NovoPrazo {
    prazo: Option<String>,
    de: Option<String>,
}

async fn remarcar_prazo(w: Escrita, Path(id): Path<Id>, Json(p): Json<NovoPrazo>) -> Resposta {
    w.exige(|q| q.agenda.editar)?;
    let mut a = w.acao().await?;
    let prazo = a.remarcar_prazo(id, p.prazo, p.de).await?;
    w.valer(a).await?;
    Ok(aviso(format!("Prazo remarcado para {}.", prazo.format("%d/%m"))))
}

// ---- a Manutenção ---------------------------------------------------------------------------

fn ve_a_manutencao(l: &Ligado) -> Result<(), Falha> {
    if l.quem().manutencao.ler { Ok(()) } else { Err(sem_permissao()) }
}

async fn porta_da_manutencao(l: Ligado) -> Resposta<StatusCode> {
    ve_a_manutencao(&l)?;
    Ok(StatusCode::NO_CONTENT)
}

async fn erros_do_vigia(State(e): State<Estado>, l: Ligado, Query(r): Query<manutencao::Recorte>) -> Resposta<Json<Erros>> {
    ve_a_manutencao(&l)?;
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => manutencao_demo::erros(&r, Utc::now().timestamp(), demo.1),
        Fonte::Banco { banco, .. } => banco.erros_do_vigia(&r).await?,
    }))
}

async fn atualizacoes(State(e): State<Estado>, l: Ligado, Query(r): Query<manutencao::Recorte>) -> Resposta<Json<Atualizacoes>> {
    ve_a_manutencao(&l)?;
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => manutencao_demo::atualizacoes(&r, Utc::now().timestamp(), demo.1),
        Fonte::Banco { banco, .. } => banco.atualizacoes(&r).await?,
    }))
}

async fn programadas(State(e): State<Estado>, l: Ligado) -> Resposta<Json<Vec<Programada>>> {
    ve_a_manutencao(&l)?;
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => manutencao_demo::programadas(Utc::now().timestamp(), demo.1),
        Fonte::Banco { banco, .. } => banco.programadas().await?,
    }))
}

/// Grava, e só responde depois de avisar quem mais está com a tela aberta.
async fn valer_no_vigia(w: &Escrita, a: Acao, frase: String) -> Resposta {
    a.valer().await?;
    if let Err(e) = w.publicador.atualizar_manutencao(&w.banco).await {
        eprintln!("quadro: não leu a manutenção ({e})");
    }
    Ok(aviso(frase))
}

async fn ignorar_erro(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.manutencao.editar)?;
    let mut a = w.acao().await?;
    let frase = a.ignorar_erro(id).await?;
    valer_no_vigia(&w, a, frase).await
}

#[derive(Deserialize)]
struct Ignorar {
    padrao: Option<String>,
    sistema: Option<Id>,
}

async fn ignorar(w: Escrita, Json(i): Json<Ignorar>) -> Resposta {
    w.exige(|q| q.manutencao.editar)?;
    let mut a = w.acao().await?;
    let frase = a.ignorar(i.padrao, i.sistema).await?;
    valer_no_vigia(&w, a, frase).await
}

async fn deixar_de_ignorar(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.manutencao.editar)?;
    let mut a = w.acao().await?;
    let frase = a.deixar_de_ignorar(id).await?;
    valer_no_vigia(&w, a, frase).await
}

// ---- o Funil de Vendas ----------------------------------------------------------------------

fn ve_o_funil(l: &Ligado) -> Result<(), Falha> {
    if l.quem().funil.ler { Ok(()) } else { Err(sem_permissao()) }
}

async fn porta_do_funil(l: Ligado) -> Resposta<StatusCode> {
    ve_o_funil(&l)?;
    Ok(StatusCode::NO_CONTENT)
}

async fn o_funil(State(e): State<Estado>, l: Ligado) -> Resposta<Json<Funil>> {
    ve_o_funil(&l)?;
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => funil_demo::funil(Utc::now().timestamp(), demo.1),
        Fonte::Banco { banco, .. } => banco.funil(l.quem()).await?,
    }))
}

async fn historia_do_lead(State(e): State<Estado>, l: Ligado, Path(id): Path<Id>) -> Resposta<Json<Historia>> {
    ve_o_funil(&l)?;
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => funil_demo::historia(id, Utc::now().timestamp(), demo.1),
        Fonte::Banco { banco, .. } => banco.historia_do_lead(id, l.quem()).await?,
    }))
}

/// Grava, e só responde depois de avisar quem mais está com a tela aberta.
async fn valer_no_funil(w: &Escrita, a: Acao) -> Result<(), Falha> {
    a.valer().await?;
    if let Err(e) = w.publicador.atualizar_funil(&w.banco).await {
        eprintln!("quadro: não leu o funil ({e})");
    }
    Ok(())
}

async fn criar_lead(w: Escrita, Json(d): Json<funil::Dados>) -> Resposta {
    w.exige(|q| q.funil.incluir)?;
    let mut a = w.acao().await?;
    let id = a.criar_lead(d).await?;
    valer_no_funil(&w, a).await?;
    Ok(Json(json!({ "aviso": "Lead cadastrado.", "id": id })))
}

async fn mudar_lead(w: Escrita, Path(id): Path<Id>, Json(d): Json<funil::Dados>) -> Resposta {
    w.exige(|q| q.funil.editar)?;
    let mut a = w.acao().await?;
    a.mudar_lead(id, d).await?;
    valer_no_funil(&w, a).await?;
    Ok(feito())
}

async fn mover_lead(w: Escrita, Path(id): Path<Id>, Json(m): Json<funil::Mudanca>) -> Resposta {
    w.exige(|q| q.funil.editar)?;
    let mut a = w.acao().await?;
    let frase = a.mover_lead(id, m).await?;
    valer_no_funil(&w, a).await?;
    // O lead que vira cliente avisa quem acompanha o comercial.
    w.tocar_sinos().await;
    Ok(aviso(frase))
}

async fn excluir_lead(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.funil.excluir)?;
    let mut a = w.acao().await?;
    a.excluir_lead(id).await?;
    valer_no_funil(&w, a).await?;
    Ok(aviso("Lead removido."))
}

async fn comentar_lead(w: Escrita, Path(id): Path<Id>, Json(t): Json<Texto>) -> Resposta {
    w.exige(|q| q.funil.editar)?;
    let mut a = w.acao().await?;
    a.comentar_lead(id, t.texto).await?;
    valer_no_funil(&w, a).await?;
    Ok(feito())
}

async fn anexar_ao_lead(w: Escrita, Path(id): Path<Id>, corpo: Multipart) -> Resposta {
    w.exige(|q| q.funil.editar)?;
    let (_, arquivos) = formulario::<Value>(corpo).await?;
    if arquivos.is_empty() {
        return regra("Escolha um arquivo.")?;
    }
    anexos::conferir(&arquivos, false, Dono::Lead)?;
    let mut a = w.acao().await?;
    let prontos = anexos::gravar(&w.casa.pasta, arquivos, Dono::Lead).await?;
    let gravou = match a.anexar_ao_lead(id, &prontos).await {
        Ok(()) => valer_no_funil(&w, a).await,
        Err(e) => Err(e.into()),
    };
    if gravou.is_err() {
        anexos::apagar_prontos(&w.casa.pasta, &prontos).await;
    }
    gravou.map(|()| feito())
}

async fn ver_anexo_do_lead(State(e): State<Estado>, l: Ligado, Path(id): Path<Id>) -> Resposta<Response> {
    ve_o_funil(&l)?;
    let sumiu = || Erro::NaoAchou("Anexo não encontrado no servidor.");
    let Fonte::Banco { banco, casa, .. } = &e.fonte else { return Err(sumiu().into()) };
    let (caminho, mime, nome) = banco.arquivo_do_lead(id, l.quem()).await?.ok_or_else(sumiu)?;
    let arquivo = anexos::dentro(&casa.pasta, &caminho).ok_or_else(sumiu)?;
    let bytes = tokio::fs::read(arquivo).await.map_err(|_| sumiu())?;
    let mime = mime.unwrap_or_else(|| "application/octet-stream".into());
    Ok(entregar(bytes, mime.clone(), &mime, nome))
}

async fn excluir_anexo_do_lead(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.funil.editar)?;
    let mut a = w.acao().await?;
    let caminhos = a.excluir_anexo_do_lead(id).await?;
    valer_no_funil(&w, a).await?;
    anexos::apagar(&w.casa.pasta, &caminhos).await;
    Ok(feito())
}

// ---- Revendas e clientes --------------------------------------------------------------------

fn ve_a_carteira(l: &Ligado) -> Result<(), Falha> {
    if l.quem().ve_a_carteira() { Ok(()) } else { Err(sem_permissao()) }
}

async fn porta_das_revendas(l: Ligado) -> Resposta<StatusCode> {
    if l.quem().revendas.ler { Ok(StatusCode::NO_CONTENT) } else { Err(sem_permissao()) }
}

async fn porta_dos_clientes(l: Ligado) -> Resposta<StatusCode> {
    if l.quem().clientes.ler { Ok(StatusCode::NO_CONTENT) } else { Err(sem_permissao()) }
}

async fn carteira(State(e): State<Estado>, l: Ligado) -> Resposta<Json<Carteira>> {
    ve_a_carteira(&l)?;
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => clientes_demo::carteira(registro::agora().date(), demo.1),
        Fonte::Banco { banco, .. } => banco.carteira(l.quem()).await?,
    }))
}

async fn ficha_do_cliente(State(e): State<Estado>, l: Ligado, Path(id): Path<Id>) -> Resposta<Json<clientes::Ficha>> {
    if !l.quem().clientes.ler {
        return Err(sem_permissao());
    }
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => clientes_demo::ficha(id, registro::agora().date(), demo.1)
            .ok_or(Erro::NaoAchou("Este cliente não existe mais."))?,
        Fonte::Banco { banco, .. } => banco.ficha_do_cliente(id).await?,
    }))
}

/// Grava, e só responde depois de avisar quem mais está com a tela aberta.
async fn valer_na_carteira(w: &Escrita, a: Acao) -> Result<(), Falha> {
    a.valer().await?;
    if let Err(e) = w.publicador.atualizar_carteira(&w.banco).await {
        eprintln!("quadro: não leu as revendas e os clientes ({e})");
    }
    Ok(())
}

async fn criar_revenda(w: Escrita, Json(d): Json<clientes::DadosDaRevenda>) -> Resposta {
    w.exige(|q| q.revendas.incluir)?;
    let mut a = w.acao().await?;
    let id = a.criar_revenda(d).await?;
    valer_na_carteira(&w, a).await?;
    Ok(Json(json!({ "aviso": "Revenda cadastrada com sucesso.", "id": id })))
}

async fn mudar_revenda(w: Escrita, Path(id): Path<Id>, Json(d): Json<clientes::DadosDaRevenda>) -> Resposta {
    w.exige(|q| q.revendas.editar)?;
    let mut a = w.acao().await?;
    a.mudar_revenda(id, d).await?;
    valer_na_carteira(&w, a).await?;
    Ok(feito())
}

async fn excluir_revenda(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.revendas.excluir)?;
    let mut a = w.acao().await?;
    a.excluir_revenda(id).await?;
    valer_na_carteira(&w, a).await?;
    Ok(aviso("Revenda removida."))
}

async fn provisionar_revenda(w: Escrita, Path(id): Path<Id>, Json(d): Json<clientes::Administrador>) -> Resposta {
    w.exige(|q| q.revendas.incluir)?;
    let mut a = w.acao().await?;
    let frase = a.provisionar_revenda(id, d, &w.contrato, &w.chaveiro).await?;
    valer_na_carteira(&w, a).await?;
    Ok(aviso(frase))
}

async fn criar_cliente(w: Escrita, Json(d): Json<clientes::Dados>) -> Resposta {
    w.exige(|q| q.clientes.incluir)?;
    let mut a = w.acao().await?;
    let id = a.criar_cliente(d, &w.contrato, &w.chaveiro).await?;
    valer_na_carteira(&w, a).await?;
    // O pedido de licença avisa quem libera.
    w.tocar_sinos().await;
    Ok(Json(json!({ "aviso": "Cliente cadastrado com sucesso.", "id": id })))
}

async fn mudar_cliente(w: Escrita, Path(id): Path<Id>, Json(d): Json<clientes::Dados>) -> Resposta {
    w.exige(|q| q.clientes.editar)?;
    let mut a = w.acao().await?;
    a.mudar_cliente(id, d).await?;
    valer_na_carteira(&w, a).await?;
    Ok(feito())
}

async fn excluir_cliente(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.clientes.excluir)?;
    let mut a = w.acao().await?;
    a.excluir_cliente(id).await?;
    valer_na_carteira(&w, a).await?;
    Ok(aviso("Cliente removido."))
}

#[derive(Deserialize)]
struct SeUsa {
    usa: bool,
}

async fn trocar_sistema(w: Escrita, Path((id, sistema)): Path<(Id, Id)>, Json(d): Json<SeUsa>) -> Resposta {
    w.exige(|q| q.clientes.editar)?;
    let mut a = w.acao().await?;
    a.trocar_sistema(id, sistema, d.usa).await?;
    valer_na_carteira(&w, a).await?;
    Ok(feito())
}

async fn operar_licenca(w: Escrita, Path((id, sistema)): Path<(Id, Id)>, Json(o): Json<clientes::Operacao>) -> Resposta {
    w.exige(|q| o.gesto.pode(q))?;
    let mut a = w.acao().await?;
    let frase = a.operar_licenca(id, sistema, o, &w.contrato, &w.chaveiro).await?;
    valer_na_carteira(&w, a).await?;
    w.tocar_sinos().await;
    Ok(aviso(frase))
}

// ---- Produtos -------------------------------------------------------------------------------

async fn porta_dos_produtos(l: Ligado) -> Resposta<StatusCode> {
    if l.quem().produtos.ler { Ok(StatusCode::NO_CONTENT) } else { Err(sem_permissao()) }
}

async fn catalogo(State(e): State<Estado>, l: Ligado) -> Resposta<Json<Catalogo>> {
    if !l.quem().produtos.ler {
        return Err(sem_permissao());
    }
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => produtos_demo::catalogo(registro::agora().date(), demo.1),
        Fonte::Banco { banco, .. } => banco.catalogo().await?,
    }))
}

async fn historico_do_produto(State(e): State<Estado>, l: Ligado, Path(id): Path<Id>) -> Resposta<Json<produtos::Historico>> {
    if !(l.quem().produtos.ler && l.quem().produtos.historico) {
        return Err(sem_permissao());
    }
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => produtos_demo::historico(id, registro::agora(), demo.1),
        Fonte::Banco { banco, .. } => banco.historico_do_produto(id).await?,
    }))
}

/// Grava e avisa quem mais está olhando. O nome e o ícone aparecem também no quadro de tarefas.
async fn valer_nos_produtos(w: &Escrita, a: Acao) -> Result<(), Falha> {
    a.valer().await?;
    if let Err(e) = w.publicador.atualizar_produtos(&w.banco).await {
        eprintln!("quadro: não leu os produtos ({e})");
    }
    if let Err(e) = w.publicador.atualizar(&w.banco).await {
        eprintln!("quadro: gravou, mas não releu ({e})");
    }
    Ok(())
}

async fn criar_produto(w: Escrita, Json(d): Json<produtos::Dados>) -> Resposta {
    w.exige(|q| q.produtos.incluir)?;
    let mut a = w.acao().await?;
    let id = a.criar_produto(d, &w.chaveiro).await?;
    valer_nos_produtos(&w, a).await?;
    Ok(Json(json!({ "aviso": "Cadastrado.", "id": id })))
}

async fn mudar_produto(w: Escrita, Path(id): Path<Id>, Json(d): Json<produtos::Dados>) -> Resposta {
    w.exige(|q| q.produtos.editar)?;
    let mut a = w.acao().await?;
    a.mudar_produto(id, d, &w.chaveiro).await?;
    valer_nos_produtos(&w, a).await?;
    Ok(feito())
}

/// Quem cadastra também escolhe o ícone do que acabou de cadastrar.
async fn trocar_icone(w: Escrita, Path(id): Path<Id>, bytes: axum::body::Bytes) -> Resposta {
    w.exige(|q| q.produtos.editar || q.produtos.incluir)?;
    let mut a = w.acao().await?;
    let slug = a.identificador_do_produto(id).await?;
    if !w.quem.produtos.editar && produtos::versao_do_icone(&w.casa.pasta, &slug).is_some() {
        return Err(sem_permissao());
    }
    produtos::gravar_icone(&w.casa.pasta, &slug, bytes.to_vec()).await?;
    valer_nos_produtos(&w, a).await?;
    Ok(aviso("Ícone trocado."))
}

async fn tirar_icone(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.produtos.editar)?;
    let mut a = w.acao().await?;
    let slug = a.identificador_do_produto(id).await?;
    produtos::tirar_icone(&w.casa.pasta, &slug).await?;
    valer_nos_produtos(&w, a).await?;
    Ok(aviso("Ícone removido."))
}

async fn criar_preco(w: Escrita, Path(id): Path<Id>, Json(d): Json<produtos::DadosDoPreco>) -> Resposta {
    w.exige(|q| q.produtos.incluir)?;
    let mut a = w.acao().await?;
    a.criar_preco(id, d).await?;
    valer_nos_produtos(&w, a).await?;
    Ok(aviso("Preço cadastrado."))
}

async fn excluir_preco(w: Escrita, Path((id, preco)): Path<(Id, Id)>) -> Resposta {
    w.exige(|q| q.produtos.excluir)?;
    let mut a = w.acao().await?;
    a.excluir_preco(id, preco).await?;
    valer_nos_produtos(&w, a).await?;
    Ok(aviso("Preço removido."))
}

// ---- Faturamento ----------------------------------------------------------------------------

#[derive(Deserialize)]
struct DoMes {
    #[serde(default)]
    competencia: String,
}

async fn porta_do_faturamento(l: Ligado) -> Resposta<StatusCode> {
    if l.quem().faturamento.ler { Ok(StatusCode::NO_CONTENT) } else { Err(sem_permissao()) }
}

/// Sem mês no endereço, ou com um que não existe, é o de hoje.
async fn ciclo(e: &Estado, l: &Ligado, q: &DoMes) -> Resposta<Ciclo> {
    if !l.quem().faturamento.ler {
        return Err(sem_permissao());
    }
    let mes = Mes::ler(&q.competencia).unwrap_or_else(|| Mes::de(registro::agora().date()));
    Ok(match &e.fonte {
        Fonte::Demo(demo) => faturamento_demo::ciclo(mes, registro::agora().date(), demo.1),
        Fonte::Banco { banco, .. } => banco.faturamento(mes).await?,
    })
}

async fn faturamento(State(e): State<Estado>, l: Ligado, Query(q): Query<DoMes>) -> Resposta<Json<Ciclo>> {
    ciclo(&e, &l, &q).await.map(Json)
}

async fn planilha_do_faturamento(State(e): State<Estado>, l: Ligado, Query(q): Query<DoMes>) -> Result<Response, Falha> {
    if !l.quem().faturamento.exportar {
        return Err(sem_permissao());
    }
    let ciclo = ciclo(&e, &l, &q).await?;
    let nome = format!("faturamento-{}.csv", ciclo.competencia);
    Ok((
        [
            (header::CONTENT_TYPE, "text/csv; charset=UTF-8".to_owned()),
            (header::CONTENT_DISPOSITION, format!("attachment; filename=\"{nome}\"")),
        ],
        faturamento::planilha(&ciclo),
    )
        .into_response())
}

async fn gerar_faturamento(w: Escrita, Json(p): Json<faturamento::Pedido>) -> Resposta {
    w.exige(|q| q.faturamento.ler && q.faturamento.gerar)?;
    let mut a = w.acao().await?;
    let frase = a.gerar_faturamento(p).await?;
    a.valer().await?;
    if let Err(e) = w.publicador.atualizar_faturamento(&w.banco).await {
        eprintln!("quadro: não leu o faturamento ({e})");
    }
    if let Err(e) = w.publicador.atualizar_receitas(&w.banco).await {
        eprintln!("quadro: não leu as receitas ({e})");
    }
    w.tocar_sinos().await;
    Ok(aviso(frase))
}

// ---- Projetos -------------------------------------------------------------------------------

async fn porta_dos_projetos(_: Leitor) -> StatusCode {
    StatusCode::NO_CONTENT
}

async fn os_projetos(State(e): State<Estado>, _: Leitor) -> Resposta<Json<Projetos>> {
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => projetos_demo::projetos(&e.publicador.atual(), registro::agora().date(), demo.1),
        Fonte::Banco { banco, .. } => banco.projetos().await?,
    }))
}

async fn historia_do_projeto(State(e): State<Estado>, l: Leitor, Path(id): Path<Id>) -> Resposta<Json<HistoriaDoProjeto>> {
    let historia = match &e.fonte {
        Fonte::Demo(demo) => projetos_demo::historia(&e.publicador.atual(), id, registro::agora().date(), demo.1),
        Fonte::Banco { banco, .. } => banco.historia_do_projeto(id, l.quem()).await?,
    };
    historia.map(Json).ok_or(Falha::Acao(Erro::NaoAchou("Este projeto não existe mais.")))
}

// ---- Caixa ----------------------------------------------------------------------------------

fn ve_o_caixa(l: &Ligado) -> Result<(), Falha> {
    if l.quem().caixa.ler { Ok(()) } else { Err(sem_permissao()) }
}

async fn porta_do_caixa(l: Ligado) -> Resposta<StatusCode> {
    ve_o_caixa(&l)?;
    Ok(StatusCode::NO_CONTENT)
}

async fn o_caixa(State(e): State<Estado>, l: Ligado, Query(q): Query<receitas::Quando>) -> Resposta<Json<Caixa>> {
    ve_o_caixa(&l)?;
    let hoje = registro::agora().date();
    let periodo = q.periodo(hoje);
    let mut c = match &e.fonte {
        Fonte::Demo(demo) => contas_demo::caixa(periodo, hoje, demo.1),
        Fonte::Banco { banco, .. } => banco.caixa(periodo).await?,
    };
    // O nome do cliente e o do fornecedor são de quem pode abrir aquelas telas.
    let q = l.quem();
    for m in &mut c.itens {
        m.origem.take_if(|o| !(if o.tela == "receitas" { q.receitas.ler } else { q.despesas.ler }));
    }
    Ok(Json(c))
}

async fn ficha_da_conta(State(e): State<Estado>, l: Ligado, Path(id): Path<Id>) -> Resposta<Json<contas::Ficha>> {
    ve_o_caixa(&l)?;
    let ficha = match &e.fonte {
        Fonte::Demo(demo) => contas_demo::ficha(id, registro::agora(), demo.1),
        Fonte::Banco { banco, .. } => banco.ficha_da_conta(id, l.quem()).await?,
    };
    ficha.map(Json).ok_or(Falha::Acao(Erro::NaoAchou("Esta conta não existe mais.")))
}

/// Grava e avisa quem mais está olhando.
async fn valer_no_caixa(w: &Escrita, a: Acao) -> Result<(), Falha> {
    a.valer().await?;
    if let Err(e) = w.publicador.atualizar_caixa(&w.banco).await {
        eprintln!("quadro: não leu o caixa ({e})");
    }
    Ok(())
}

async fn criar_conta(w: Escrita, Json(d): Json<contas::Dados>) -> Resposta {
    w.exige(|q| q.caixa.ler && q.caixa.incluir)?;
    let mut a = w.acao().await?;
    let id = a.criar_conta(d).await?;
    valer_no_caixa(&w, a).await?;
    Ok(Json(json!({ "aviso": "Conta cadastrada.", "id": id })))
}

async fn mudar_conta(w: Escrita, Path(id): Path<Id>, Json(d): Json<contas::Dados>) -> Resposta {
    w.exige(|q| q.caixa.ler && q.caixa.editar)?;
    let mut a = w.acao().await?;
    a.mudar_conta(id, d).await?;
    valer_no_caixa(&w, a).await?;
    Ok(aviso("Conta atualizada."))
}

async fn excluir_conta(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.caixa.ler && q.caixa.excluir)?;
    let mut a = w.acao().await?;
    a.excluir_conta(id).await?;
    valer_no_caixa(&w, a).await?;
    Ok(aviso("Conta removida."))
}

async fn acertar_saldo(w: Escrita, Path(id): Path<Id>, Json(d): Json<contas::Acerto>) -> Resposta {
    w.exige(|q| q.caixa.ler && q.caixa.editar)?;
    let mut a = w.acao().await?;
    a.acertar_saldo(id, d).await?;
    valer_no_caixa(&w, a).await?;
    Ok(aviso("Saldo acertado."))
}

async fn desfazer_acerto(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.caixa.ler && q.caixa.excluir)?;
    let mut a = w.acao().await?;
    a.desfazer_acerto(id).await?;
    valer_no_caixa(&w, a).await?;
    Ok(aviso("Acerto desfeito."))
}

// ---- Cobrança de revendas -------------------------------------------------------------------

fn ve_os_boletos(l: &Ligado) -> Result<(), Falha> {
    if l.quem().boletos.ler { Ok(()) } else { Err(sem_permissao()) }
}

async fn porta_dos_boletos(l: Ligado) -> Resposta<StatusCode> {
    ve_os_boletos(&l)?;
    Ok(StatusCode::NO_CONTENT)
}

async fn os_boletos(State(e): State<Estado>, l: Ligado) -> Resposta<Json<Boletos>> {
    ve_os_boletos(&l)?;
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => boletos_demo::boletos(registro::agora(), demo.1),
        Fonte::Banco { banco, mp, .. } => banco.boletos(mp).await?,
    }))
}

/// Grava e avisa quem mais está olhando. O Faturamento primeiro: as outras duas usam a marca dele.
async fn valer_nos_boletos(w: &Escrita, a: Acao) -> Result<(), Falha> {
    a.valer().await?;
    let p = &w.publicador;
    for lido in [p.atualizar_faturamento(&w.banco).await, p.atualizar_boletos(&w.banco).await, p.atualizar_receitas(&w.banco).await, p.atualizar_caixa(&w.banco).await] {
        if let Err(e) = lido {
            eprintln!("quadro: não leu a cobrança de revendas ({e})");
        }
    }
    Ok(())
}

async fn mudar_cobranca_da_revenda(w: Escrita, Path(id): Path<Id>, Json(d): Json<boletos::Dados>) -> Resposta {
    w.exige(|q| q.boletos.ler && q.boletos.editar)?;
    let mut a = w.acao().await?;
    a.mudar_cobranca_da_revenda(id, d).await?;
    valer_nos_boletos(&w, a).await?;
    Ok(feito())
}

#[derive(Deserialize)]
struct PrecoPorCliente {
    valor: i64,
}
async fn mudar_preco_por_cliente(w: Escrita, Path((id, sistema)): Path<(Id, Id)>, Json(d): Json<PrecoPorCliente>) -> Resposta {
    w.exige(|q| q.boletos.ler && q.boletos.editar)?;
    let mut a = w.acao().await?;
    a.preco_por_cliente(id, sistema, d.valor).await?;
    valer_nos_boletos(&w, a).await?;
    Ok(aviso("Preço atualizado."))
}

#[derive(Deserialize)]
struct SeCobra {
    sistema: Id,
    cobra: bool,
}
async fn cobrar_cliente(w: Escrita, Path((id, cliente)): Path<(Id, Id)>, Json(d): Json<SeCobra>) -> Resposta {
    w.exige(|q| q.boletos.ler && q.boletos.editar)?;
    let mut a = w.acao().await?;
    a.cobrar_cliente(id, cliente, d.sistema, d.cobra).await?;
    valer_nos_boletos(&w, a).await?;
    Ok(feito())
}

async fn emitir_boleto(w: Escrita, Path(id): Path<Id>, Json(d): Json<boletos::Emissao>) -> Resposta {
    w.exige(|q| q.boletos.ler && q.boletos.emitir)?;
    sem_parar_no_meio(async move {
        let _vez = w.mp.vez.acquire().await;
        let mut a = w.acao().await?;
        let r = a.emitir_boleto(id, d, &w.mp).await?;
        responder_do_banco(&w, a, r).await
    })
    .await
}

async fn conferir_boleto(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.boletos.ler && q.boletos.editar)?;
    sem_parar_no_meio(async move {
        let _vez = w.mp.vez.acquire().await;
        let mut a = w.acao().await?;
        let r = a.conferir_boleto(id, &w.mp).await?;
        responder_do_banco(&w, a, r).await
    })
    .await
}

/// Quem fecha a aba no meio não pode deixar um boleto feito lá e não gravado aqui.
async fn sem_parar_no_meio(f: impl Future<Output = Resposta> + Send + 'static) -> Resposta {
    tokio::spawn(f).await.unwrap_or_else(|e| {
        eprintln!("boletos: parou no meio ({e})");
        Err(Falha::Acao(Erro::Regra("Algo deu errado no meio do caminho. Confira a cobrança antes de tentar de novo.".into())))
    })
}

/// Mesmo o que não deu certo deixa algo gravado: o motivo, ou como o boleto está.
async fn responder_do_banco(w: &Escrita, a: Acao, r: boletos::NoBanco) -> Resposta {
    valer_nos_boletos(w, a).await?;
    w.tocar_sinos().await;
    r.map(aviso).map_err(|f| Falha::Acao(Erro::Regra(f)))
}

// ---- Despesas -------------------------------------------------------------------------------

fn ve_as_despesas(l: &Ligado) -> Result<(), Falha> {
    if l.quem().despesas.ler { Ok(()) } else { Err(sem_permissao()) }
}

async fn porta_das_despesas(l: Ligado) -> Resposta<StatusCode> {
    ve_as_despesas(&l)?;
    Ok(StatusCode::NO_CONTENT)
}

async fn as_despesas(State(e): State<Estado>, l: Ligado, Query(q): Query<receitas::Quando>) -> Resposta<Json<Despesas>> {
    ve_as_despesas(&l)?;
    let hoje = registro::agora().date();
    let periodo = q.periodo(hoje);
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => despesas_demo::despesas(periodo, hoje, demo.1),
        Fonte::Banco { banco, .. } => banco.despesas(periodo).await?,
    }))
}

async fn ficha_da_despesa(State(e): State<Estado>, l: Ligado, Path(id): Path<Id>) -> Resposta<Json<despesas::Ficha>> {
    ve_as_despesas(&l)?;
    let ficha = match &e.fonte {
        Fonte::Demo(demo) => despesas_demo::ficha(id, registro::agora(), demo.1),
        Fonte::Banco { banco, .. } => banco.ficha_da_despesa(id, l.quem()).await?,
    };
    ficha.map(Json).ok_or(Falha::Acao(Erro::NaoAchou("Esta despesa não existe mais.")))
}

async fn ficha_da_recorrente(State(e): State<Estado>, l: Ligado, Path(id): Path<Id>) -> Resposta<Json<despesas::FichaDaRecorrente>> {
    ve_as_despesas(&l)?;
    let ficha = match &e.fonte {
        Fonte::Demo(demo) => despesas_demo::ficha_da_recorrente(id, registro::agora(), demo.1),
        Fonte::Banco { banco, .. } => banco.ficha_da_recorrente(id, l.quem()).await?,
    };
    ficha.map(Json).ok_or(Falha::Acao(Erro::NaoAchou("Esta recorrente não existe mais.")))
}

/// Os fornecedores, para o formulário. Só quem lança ou muda precisa deles.
async fn listas_da_despesa(State(e): State<Estado>, l: Ligado) -> Resposta<Json<Vec<receitas::Nome>>> {
    let eu = l.quem().despesas;
    if !(eu.ler && (eu.incluir || eu.editar)) {
        return Err(sem_permissao());
    }
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => despesas_demo::fornecedores(demo.1),
        Fonte::Banco { banco, .. } => banco.fornecedores().await?,
    }))
}

/// Grava e avisa quem mais está olhando.
async fn valer_nas_despesas(w: &Escrita, a: Acao) -> Result<(), Falha> {
    a.valer().await?;
    if let Err(e) = w.publicador.atualizar_despesas(&w.banco).await {
        eprintln!("quadro: não leu as despesas ({e})");
    }
    Ok(())
}

async fn criar_despesa(w: Escrita, Json(d): Json<despesas::Dados>) -> Resposta {
    w.exige(|q| q.despesas.ler && q.despesas.incluir)?;
    let mut a = w.acao().await?;
    let id = a.criar_despesa(d).await?;
    valer_nas_despesas(&w, a).await?;
    Ok(Json(json!({ "aviso": "Despesa lançada.", "id": id })))
}

async fn mudar_despesa(w: Escrita, Path(id): Path<Id>, Json(d): Json<despesas::Dados>) -> Resposta {
    w.exige(|q| q.despesas.ler && q.despesas.editar)?;
    let mut a = w.acao().await?;
    a.mudar_despesa(id, d).await?;
    valer_nas_despesas(&w, a).await?;
    Ok(aviso("Despesa atualizada."))
}

async fn excluir_despesa(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.despesas.ler && q.despesas.excluir)?;
    let mut a = w.acao().await?;
    let caminhos = a.excluir_despesa(id).await?;
    valer_nas_despesas(&w, a).await?;
    anexos::apagar(&w.casa.pasta, &caminhos).await;
    Ok(aviso("Despesa removida."))
}

async fn pagar_despesa(w: Escrita, Path(id): Path<Id>, Json(b): Json<receitas::Baixa>) -> Resposta {
    w.exige(|q| q.despesas.ler && q.despesas.editar)?;
    let mut a = w.acao().await?;
    a.pagar_despesa(id, b).await?;
    valer_nas_despesas(&w, a).await?;
    Ok(aviso("Paga. A saída está no Caixa."))
}

async fn pagar_despesas(w: Escrita, Json(b): Json<receitas::BaixaDeVarias>) -> Resposta {
    w.exige(|q| q.despesas.ler && q.despesas.editar)?;
    let mut a = w.acao().await?;
    let n = a.pagar_despesas(b).await?;
    valer_nas_despesas(&w, a).await?;
    Ok(aviso(if n == 1 { "Paga. A saída está no Caixa.".into() } else { format!("{n} despesas pagas. As saídas estão no Caixa.") }))
}

async fn desfazer_pagamento(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.despesas.ler && q.despesas.editar)?;
    let mut a = w.acao().await?;
    let havia = a.desfazer_pagamento(id).await?;
    valer_nas_despesas(&w, a).await?;
    Ok(aviso(if havia { "Pagamento desfeito. O dinheiro voltou para o Caixa." } else { "Pagamento desfeito. O Caixa não mudou." }))
}

async fn cancelar_despesa(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.despesas.ler && q.despesas.editar)?;
    let mut a = w.acao().await?;
    a.cancelar_despesa(id, true).await?;
    valer_nas_despesas(&w, a).await?;
    Ok(aviso("Despesa cancelada."))
}

async fn reabrir_despesa(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.despesas.ler && q.despesas.editar)?;
    let mut a = w.acao().await?;
    a.cancelar_despesa(id, false).await?;
    valer_nas_despesas(&w, a).await?;
    Ok(aviso("Despesa em aberto de novo."))
}

async fn criar_recorrente(w: Escrita, Json(d): Json<despesas::Dados>) -> Resposta {
    w.exige(|q| q.despesas.ler && q.despesas.incluir)?;
    let mut a = w.acao().await?;
    let (id, lancada) = a.criar_recorrente(d).await?;
    valer_nas_despesas(&w, a).await?;
    let aviso = if lancada.is_some() { "Recorrente cadastrada. A conta deste mês já está na lista." } else { "Recorrente cadastrada." };
    Ok(Json(json!({ "aviso": aviso, "id": id })))
}

async fn mudar_recorrente(w: Escrita, Path(id): Path<Id>, Json(d): Json<despesas::Dados>) -> Resposta {
    w.exige(|q| q.despesas.ler && q.despesas.editar)?;
    let mut a = w.acao().await?;
    let frase = match d.ativa {
        Some(true) => "Recorrente reativada.",
        Some(false) => "Recorrente pausada. Não lança mais nada até ser reativada.",
        None => "Recorrente atualizada. Vale para as próximas contas.",
    };
    a.mudar_recorrente(id, d).await?;
    valer_nas_despesas(&w, a).await?;
    Ok(aviso(frase))
}

async fn excluir_recorrente(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.despesas.ler && q.despesas.excluir)?;
    let mut a = w.acao().await?;
    a.excluir_recorrente(id).await?;
    valer_nas_despesas(&w, a).await?;
    Ok(aviso("Recorrente removida. As contas já lançadas continuam na lista."))
}

/// Nascem contas novas: pede incluir, e não editar, como no PHP.
async fn lancar_recorrentes(w: Escrita, Json(l): Json<despesas::Lancar>) -> Resposta {
    w.exige(|q| q.despesas.ler && q.despesas.incluir)?;
    let mut a = w.acao().await?;
    let ids = a.lancar_recorrentes(l).await?;
    valer_nas_despesas(&w, a).await?;
    let frase = if ids.len() == 1 { "Conta lançada.".into() } else { format!("{} contas lançadas.", ids.len()) };
    Ok(Json(json!({ "aviso": frase, "id": ids[0] })))
}

async fn anexar_a_despesa(w: Escrita, Path(id): Path<Id>, corpo: Multipart) -> Resposta {
    w.exige(|q| q.despesas.ler && q.despesas.incluir)?;
    let (d, arquivos) = formulario::<DoAnexo>(corpo).await?;
    if arquivos.is_empty() {
        return regra("Escolha um arquivo.")?;
    }
    anexos::conferir(&arquivos, false, Dono::Despesa)?;
    let mut a = w.acao().await?;
    let prontos = anexos::gravar(&w.casa.pasta, arquivos, Dono::Despesa).await?;
    let gravou = match a.anexar_a_despesa(id, &d.tipo, &prontos).await {
        Ok(()) => valer_nas_despesas(&w, a).await,
        Err(e) => Err(e.into()),
    };
    if gravou.is_err() {
        anexos::apagar_prontos(&w.casa.pasta, &prontos).await;
    }
    gravou.map(|()| feito())
}

async fn ver_anexo_da_despesa(State(e): State<Estado>, l: Ligado, Path(id): Path<Id>) -> Resposta<Response> {
    if !(l.quem().despesas.ler && l.quem().despesas.baixar) {
        return Err(sem_permissao());
    }
    let sumiu = || Erro::NaoAchou("Anexo não encontrado no servidor.");
    let Fonte::Banco { banco, casa, .. } = &e.fonte else { return Err(sumiu().into()) };
    let (despesa, caminho, nome) = banco.arquivo_da_despesa(id).await?.ok_or_else(sumiu)?;
    let arquivo = anexos::dentro(&casa.pasta, &caminho).ok_or_else(sumiu)?;
    let bytes = tokio::fs::read(arquivo).await.map_err(|_| sumiu())?;
    banco.anotar_download_da_despesa(l.quem(), despesa, &nome).await?;
    Ok(sem_guardar(bytes, nome))
}

async fn excluir_anexo_da_despesa(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.despesas.ler && q.despesas.excluir)?;
    let mut a = w.acao().await?;
    let caminhos = a.excluir_anexo_da_despesa(id).await?;
    valer_nas_despesas(&w, a).await?;
    anexos::apagar(&w.casa.pasta, &caminhos).await;
    Ok(feito())
}

/// Guardado no navegador, o segundo download não passaria por aqui e ninguém saberia dele.
fn sem_guardar(pdf: Vec<u8>, nome: String) -> Response {
    let mut r = entregar(pdf, "application/pdf".into(), "application/pdf", nome);
    r.headers_mut().insert(header::CACHE_CONTROL, HeaderValue::from_static("no-store"));
    r
}

// ---- Receitas -------------------------------------------------------------------------------

fn ve_as_receitas(l: &Ligado) -> Result<(), Falha> {
    if l.quem().receitas.ler { Ok(()) } else { Err(sem_permissao()) }
}

async fn porta_das_receitas(l: Ligado) -> Resposta<StatusCode> {
    ve_as_receitas(&l)?;
    Ok(StatusCode::NO_CONTENT)
}

async fn as_receitas(State(e): State<Estado>, l: Ligado, Query(q): Query<receitas::Quando>) -> Resposta<Json<Receitas>> {
    ve_as_receitas(&l)?;
    let periodo = q.periodo(registro::agora().date());
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => receitas_demo::receitas(periodo, registro::agora().date(), demo.1),
        Fonte::Banco { banco, .. } => banco.receitas(periodo).await?,
    }))
}

async fn ficha_da_receita(State(e): State<Estado>, l: Ligado, Path(id): Path<Id>) -> Resposta<Json<receitas::Ficha>> {
    ve_as_receitas(&l)?;
    let ficha = match &e.fonte {
        Fonte::Demo(demo) => receitas_demo::ficha(id, registro::agora(), demo.1),
        Fonte::Banco { banco, .. } => banco.ficha_da_receita(id, l.quem()).await?,
    };
    ficha.map(Json).ok_or(Falha::Acao(Erro::NaoAchou("Esta receita não existe mais.")))
}

/// Revendas, clientes e produtos, para o formulário. Só quem lança ou muda precisa deles.
async fn listas_da_receita(State(e): State<Estado>, l: Ligado) -> Resposta<Json<receitas::Listas>> {
    if !(l.quem().receitas.incluir || l.quem().receitas.editar) {
        return Err(sem_permissao());
    }
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => receitas_demo::listas(demo.1),
        Fonte::Banco { banco, .. } => banco.listas_da_receita().await?,
    }))
}

/// Grava e avisa quem mais está olhando. A cobrança da revenda aparece também no Faturamento.
async fn valer_nas_receitas(w: &Escrita, a: Acao) -> Result<(), Falha> {
    a.valer().await?;
    if let Err(e) = w.publicador.atualizar_faturamento(&w.banco).await {
        eprintln!("quadro: não leu o faturamento ({e})");
    }
    if let Err(e) = w.publicador.atualizar_receitas(&w.banco).await {
        eprintln!("quadro: não leu as receitas ({e})");
    }
    Ok(())
}

async fn criar_receita(w: Escrita, Json(d): Json<receitas::Dados>) -> Resposta {
    w.exige(|q| q.receitas.ler && q.receitas.incluir)?;
    let mut a = w.acao().await?;
    let id = a.criar_receita(d).await?;
    valer_nas_receitas(&w, a).await?;
    Ok(Json(json!({ "aviso": "Receita lançada.", "id": id })))
}

async fn mudar_receita(w: Escrita, Path(id): Path<Id>, Json(d): Json<receitas::Dados>) -> Resposta {
    w.exige(|q| q.receitas.ler && q.receitas.editar)?;
    let mut a = w.acao().await?;
    a.mudar_receita(id, d).await?;
    valer_nas_receitas(&w, a).await?;
    Ok(aviso("Receita atualizada."))
}

async fn excluir_receita(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.receitas.ler && q.receitas.excluir)?;
    let mut a = w.acao().await?;
    let caminhos = a.excluir_receita(id).await?;
    valer_nas_receitas(&w, a).await?;
    anexos::apagar(&w.casa.pasta, &caminhos).await;
    Ok(aviso("Receita removida."))
}

async fn baixar_receita(w: Escrita, Path(id): Path<Id>, Json(b): Json<receitas::Baixa>) -> Resposta {
    w.exige(|q| q.receitas.ler && q.receitas.editar)?;
    let mut a = w.acao().await?;
    a.baixar_receita(id, b).await?;
    valer_nas_receitas(&w, a).await?;
    Ok(aviso("Recebida. A entrada está no Caixa."))
}

async fn baixar_receitas(w: Escrita, Json(b): Json<receitas::BaixaDeVarias>) -> Resposta {
    w.exige(|q| q.receitas.ler && q.receitas.editar)?;
    let mut a = w.acao().await?;
    let n = a.baixar_receitas(b).await?;
    valer_nas_receitas(&w, a).await?;
    Ok(aviso(if n == 1 { "Recebida. A entrada está no Caixa.".into() } else { format!("{n} receitas recebidas. As entradas estão no Caixa.") }))
}

async fn desfazer_recebimento(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.receitas.ler && q.receitas.editar)?;
    let mut a = w.acao().await?;
    a.desfazer_recebimento(id).await?;
    valer_nas_receitas(&w, a).await?;
    Ok(aviso("Recebimento desfeito. A entrada saiu do Caixa."))
}

async fn cancelar_receita(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.receitas.ler && q.receitas.editar)?;
    let mut a = w.acao().await?;
    a.cancelar_receita(id, true).await?;
    valer_nas_receitas(&w, a).await?;
    Ok(aviso("Receita cancelada."))
}

async fn reabrir_receita(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.receitas.ler && q.receitas.editar)?;
    let mut a = w.acao().await?;
    a.cancelar_receita(id, false).await?;
    valer_nas_receitas(&w, a).await?;
    Ok(aviso("Receita em aberto de novo."))
}

#[derive(Default, Deserialize)]
#[serde(default)]
struct DoAnexo {
    tipo: String,
}

async fn anexar_a_receita(w: Escrita, Path(id): Path<Id>, corpo: Multipart) -> Resposta {
    w.exige(|q| q.receitas.ler && q.receitas.incluir)?;
    let (d, arquivos) = formulario::<DoAnexo>(corpo).await?;
    if arquivos.is_empty() {
        return regra("Escolha um arquivo.")?;
    }
    anexos::conferir(&arquivos, false, Dono::Receita)?;
    let mut a = w.acao().await?;
    let prontos = anexos::gravar(&w.casa.pasta, arquivos, Dono::Receita).await?;
    let gravou = match a.anexar_a_receita(id, &d.tipo, &prontos).await {
        Ok(()) => valer_nas_receitas(&w, a).await,
        Err(e) => Err(e.into()),
    };
    if gravou.is_err() {
        anexos::apagar_prontos(&w.casa.pasta, &prontos).await;
    }
    gravou.map(|()| feito())
}

async fn ver_anexo_da_receita(State(e): State<Estado>, l: Ligado, Path(id): Path<Id>) -> Resposta<Response> {
    if !(l.quem().receitas.ler && l.quem().receitas.baixar) {
        return Err(sem_permissao());
    }
    let sumiu = || Erro::NaoAchou("Anexo não encontrado no servidor.");
    let Fonte::Banco { banco, casa, .. } = &e.fonte else { return Err(sumiu().into()) };
    let (receita, caminho, nome) = banco.arquivo_da_receita(id).await?.ok_or_else(sumiu)?;
    let arquivo = anexos::dentro(&casa.pasta, &caminho).ok_or_else(sumiu)?;
    let bytes = tokio::fs::read(arquivo).await.map_err(|_| sumiu())?;
    banco.anotar_download_da_receita(l.quem(), receita, &nome).await?;
    Ok(sem_guardar(bytes, nome))
}

async fn excluir_anexo_da_receita(w: Escrita, Path(id): Path<Id>) -> Resposta {
    w.exige(|q| q.receitas.ler && q.receitas.excluir)?;
    let mut a = w.acao().await?;
    let caminhos = a.excluir_anexo_da_receita(id).await?;
    valer_nas_receitas(&w, a).await?;
    anexos::apagar(&w.casa.pasta, &caminhos).await;
    Ok(feito())
}

// ---- o Monitor ------------------------------------------------------------------------------

fn ve_o_monitor(l: &Ligado) -> Result<(), Falha> {
    if l.quem().monitor.ler { Ok(()) } else { Err(sem_permissao()) }
}

async fn porta_do_monitor(l: Ligado) -> Resposta<StatusCode> {
    ve_o_monitor(&l)?;
    Ok(StatusCode::NO_CONTENT)
}

async fn retrato(e: &Estado, l: &Ligado, rota: Rota, sumiu: &'static str) -> Resposta<monitor::Retrato> {
    ve_o_monitor(l)?;
    // O que a pessoa escreve no endereço vai no pedido ao AlfaMonitor: só letra, número e o que os nomes dele usam.
    if let Rota::Servidor(id) | Rota::Cliente(id) = &rota
        && !id.bytes().all(|b| b.is_ascii_alphanumeric() || b"._:-".contains(&b))
    {
        return Err(Erro::NaoAchou(sumiu).into());
    }
    let achado = match &e.fonte {
        Fonte::Demo(demo) => monitor_demo::dados(&rota, Utc::now().timestamp(), demo.1).map(|d| monitor::da_demo(&rota, &d)),
        Fonte::Banco { banco, monitor, .. } => monitor.buscar(&rota, banco.ultimo_alerta().await?).await,
    };
    achado.ok_or_else(|| Erro::NaoAchou(sumiu).into())
}

/// As que o AlfaMonitor sempre conhece.
const SEMPRE_HA: &str = "O AlfaMonitor não conhece esta consulta.";

async fn monitor_geral(State(e): State<Estado>, l: Ligado) -> Resposta {
    ve_o_monitor(&l)?;
    // Sem a permissão da Hostinger, a consulta nem sai.
    let hostinger = async {
        if !l.quem().monitor.hostinger {
            return Ok(None);
        }
        retrato(&e, &l, Rota::Hostinger, SEMPRE_HA).await.map(Some)
    };
    let (visao, hostinger) = tokio::try_join!(retrato(&e, &l, Rota::Geral, SEMPRE_HA), hostinger)?;
    Ok(Json(json!({ "visao": visao, "hostinger": hostinger })))
}

#[derive(Deserialize)]
struct DaFonte {
    #[serde(default)]
    fonte: String,
}

async fn monitor_acesso(State(e): State<Estado>, l: Ligado, Query(q): Query<DaFonte>) -> Resposta<Json<monitor::Retrato>> {
    let fonte = monitor::FONTES.into_iter().find(|f| *f == q.fonte).unwrap_or(monitor::FONTES[0]);
    retrato(&e, &l, Rota::Acesso(fonte), SEMPRE_HA).await.map(Json)
}

async fn monitor_servidor(State(e): State<Estado>, l: Ligado, Path(slug): Path<String>) -> Resposta<Json<monitor::Retrato>> {
    retrato(&e, &l, Rota::Servidor(slug), "O AlfaMonitor não conhece este servidor.").await.map(Json)
}

async fn monitor_clientes(State(e): State<Estado>, l: Ligado) -> Resposta<Json<monitor::Retrato>> {
    retrato(&e, &l, Rota::Clientes, SEMPRE_HA).await.map(Json)
}

async fn monitor_cliente(State(e): State<Estado>, l: Ligado, Path(id): Path<String>) -> Resposta<Json<monitor::Retrato>> {
    retrato(&e, &l, Rota::Cliente(id), "O AlfaMonitor não conhece este cliente.").await.map(Json)
}

#[derive(Deserialize)]
struct QuaisIncidentes {
    #[serde(default)]
    estado: String,
    #[serde(default)]
    dias: String,
    #[serde(default)]
    sev: String,
}

async fn monitor_incidentes(
    State(e): State<Estado>,
    l: Ligado,
    Query(q): Query<QuaisIncidentes>,
) -> Resposta<Json<monitor::Retrato>> {
    let dias = q.dias.parse().ok().filter(|d| [1, 7, 30].contains(d)).unwrap_or(7);
    let rota = Rota::Incidentes {
        dias: (q.estado == "historico").then_some(dias),
        sev: ["crit", "warn"].into_iter().find(|s| *s == q.sev),
    };
    retrato(&e, &l, rota, SEMPRE_HA).await.map(Json)
}

async fn monitor_alertas(State(e): State<Estado>, l: Ligado, Query(r): Query<monitor::Recorte>) -> Resposta<Json<monitor::Alertas>> {
    ve_o_monitor(&l)?;
    Ok(Json(match &e.fonte {
        Fonte::Demo(demo) => monitor_demo::alertas(&r, Utc::now().timestamp(), demo.1),
        Fonte::Banco { banco, monitor, .. } => banco.alertas_do_monitor(&r, l.quem().monitor.hostinger, monitor).await?,
    }))
}

#[derive(Deserialize)]
struct DaJanela {
    #[serde(default)]
    janela: String,
}

impl DaJanela {
    fn qual(&self) -> Janela {
        [Janela::Semana, Janela::Mes].into_iter().find(|j| j.chave() == self.janela).unwrap_or_default()
    }
}

async fn monitor_relatorio(State(e): State<Estado>, l: Ligado, Query(q): Query<DaJanela>) -> Resposta<Json<monitor::Retrato>> {
    retrato(&e, &l, Rota::Relatorio(q.qual()), SEMPRE_HA).await.map(Json)
}

async fn monitor_exportar(State(e): State<Estado>, l: Ligado, Query(q): Query<DaJanela>) -> Result<Response, Falha> {
    ve_o_monitor(&l)?;
    if !l.quem().monitor.exportar {
        return Err(sem_permissao());
    }
    let Fonte::Banco { monitor, .. } = &e.fonte else { return Err(Falha::Demo) };
    let Some(csv) = monitor.exportar(q.qual()).await else {
        let frase = "O AlfaMonitor não respondeu; tente exportar de novo em instantes.";
        return Ok((StatusCode::SERVICE_UNAVAILABLE, Json(json!({ "erro": frase }))).into_response());
    };
    let nome = format!("alfamonitor-relatorio-{}-{}.csv", q.qual().chave(), registro::agora().format("%Y-%m-%d"));
    Ok((
        [
            (header::CONTENT_TYPE, "text/csv; charset=UTF-8".to_owned()),
            (header::CONTENT_DISPOSITION, format!("attachment; filename=\"{nome}\"")),
        ],
        csv,
    )
        .into_response())
}

async fn simular(State(e): State<Estado>) -> Response {
    let Fonte::Demo(demo) = &e.fonte else {
        return StatusCode::NOT_FOUND.into_response();
    };
    let frase = demo.simular(Utc::now().timestamp(), &e.publicador);
    Json(json!({ "frase": frase })).into_response()
}

async fn tela(uri: Uri) -> Response {
    let caminho = uri.path().trim_start_matches('/');
    let (nome, arquivo) = match Tela::get(caminho) {
        Some(a) => (caminho, a),
        // Endereço de tela cai no index; arquivo ou API que não existe é 404 mesmo.
        None if !caminho.contains('.') && !caminho.starts_with("api/") => match Tela::get("index.html") {
            Some(a) => ("index.html", a),
            None => return StatusCode::NOT_FOUND.into_response(),
        },
        None => return StatusCode::NOT_FOUND.into_response(),
    };
    // Os arquivos de `assets/` têm o conteúdo no nome: podem ficar guardados para sempre.
    let guardar = if nome.starts_with("assets/") { "public, max-age=31536000, immutable" } else { "no-cache" };
    let tipo = mime_guess::from_path(nome).first_or_octet_stream();
    (
        [(header::CONTENT_TYPE, tipo.as_ref()), (header::CACHE_CONTROL, guardar)],
        arquivo.data,
    )
        .into_response()
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn o_endereco_de_quem_pede_atravessa_o_nginx() {
        let de = |ponta: &str, lista| de_fora(ponta.parse().unwrap(), lista).to_string();
        assert_eq!(de("127.0.0.1", Some("6.6.6.6, 200.1.2.3, 127.0.0.1")), "200.1.2.3");
        assert_eq!(de("127.0.0.1", Some("200.1.2.3")), "200.1.2.3");
        assert_eq!(de("127.0.0.1", Some("6.6.6.6, lixo")), "127.0.0.1");
        assert_eq!(de("10.0.0.9", Some("6.6.6.6")), "10.0.0.9");
    }
}
