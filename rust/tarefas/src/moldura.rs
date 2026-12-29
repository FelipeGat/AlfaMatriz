//! O que fica em volta do quadro: o menu do AlfaMatriz e o sino.
//!
//! O menu é o de `layouts/navigation.blade.php` e o sino é o de `layouts/notificacoes.blade.php`:
//! mesmas portas, na mesma ordem, com a mesma permissão. O `comparativo/regras.php` abre as duas
//! telas e confere que são iguais; item novo lá aparece como falha aqui.

use std::collections::BTreeMap;

use chrono::{NaiveDate, NaiveDateTime};
use serde::Serialize;
use sqlx::Row;

use crate::banco::{Banco, quando};
use crate::dominio::{Id, Instante};
use crate::registro;
use crate::sessao::Quem;

/// Uma porta. O endereço é relativo ao AlfaMatriz; sem ele, é uma das telas deste programa.
#[derive(Debug, Clone, Copy, PartialEq, Serialize)]
pub struct Item {
    pub rotulo: &'static str,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub caminho: Option<&'static str>,
    /// Qual das telas daqui: "tarefas", "agenda", "manutencao", "monitor", "funil", "revendas", "produtos", "faturamento", "projetos", "receitas", "despesas", "caixa" ou "cobranca-revendas".
    #[serde(skip_serializing_if = "Option::is_none")]
    pub tela: Option<&'static str>,
    pub icone: &'static str,
    /// O recurso que precisa poder ler. Documentos não tem: o acesso é pela pasta.
    #[serde(skip)]
    recurso: Option<&'static str>,
}

const fn item(rotulo: &'static str, caminho: &'static str, recurso: &'static str, icone: &'static str) -> Item {
    Item { rotulo, caminho: Some(caminho), tela: None, icone, recurso: Some(recurso) }
}

const fn daqui(rotulo: &'static str, tela: &'static str, icone: &'static str) -> Item {
    Item { rotulo, caminho: None, tela: Some(tela), icone, recurso: Some(tela) }
}

const TAREFAS: Item = daqui("Tarefas", "tarefas", "view-grid");
const AGENDA: Item = daqui("Agenda", "agenda", "calendar");
const MANUTENCAO: Item = daqui("Manutenção e atualizações", "manutencao", "wrench");
const MONITOR: Item = daqui("Monitor", "monitor", "signal");
const FUNIL: Item =
    Item { rotulo: "Funil de Vendas", caminho: None, tela: Some("funil"), icone: "view-grid", recurso: Some("leads") };
const PRODUTOS: Item =
    Item { rotulo: "Produtos", caminho: None, tela: Some("produtos"), icone: "cube-outline", recurso: Some("sistemas") };
const FATURAMENTO: Item = daqui("Faturamento", "faturamento", "repeat");
/// Quem vê as tarefas vê os projetos.
const PROJETOS: Item = Item { rotulo: "Projetos", caminho: None, tela: Some("projetos"), icone: "tag", recurso: Some("tarefas") };
const CAIXA: Item = Item { rotulo: "Caixa", caminho: None, tela: Some("caixa"), icone: "banknotes", recurso: Some("financeiro") };
const BOLETOS: Item =
    Item { rotulo: "Cobrança de revendas", caminho: None, tela: Some("cobranca-revendas"), icone: "currency", recurso: Some("cobranca_revendas") };
const DESPESAS: Item =
    Item { rotulo: "Despesas", caminho: None, tela: Some("despesas"), icone: "trending-down", recurso: Some("contas_pagar") };
const RECEITAS: Item =
    Item { rotulo: "Receitas", caminho: None, tela: Some("receitas"), icone: "trending-up", recurso: Some("cobrancas") };
const DOCUMENTOS: Item =
    Item { rotulo: "Documentos", caminho: Some("/comercial/documentos"), tela: None, icone: "document", recurso: None };

const GRUPOS: [(&str, &[Item]); 6] = [
    (
        "Secretário",
        &[
            item("Meu Dia", "/secretario", "secretario", "sun"),
            item("Central de IA", "/central-ia", "central_ia", "chat"),
            item("Acompanhamentos", "/secretario/acompanhamentos", "secretario", "bell"),
            item("Minha agenda", "/secretario/agenda", "secretario", "calendar"),
            item("Reuniões", "/secretario/reunioes", "secretario", "speaker-wave"),
            item("Mensagens", "/secretario/emails", "secretario", "balao"),
            item("Suporte WhatsApp", "/suporte/whatsapp", "suporte", "balao"),
            DOCUMENTOS,
        ],
    ),
    (
        "Painéis",
        &[
            item("Centro de Controle", "/centro-controle", "dashboard", "bolt"),
            item("Financeiro", "/dashboard", "dashboard", "trending-up"),
            item("Comercial", "/comercial", "dashboard_comercial", "clipboard"),
            item("Relatórios", "/relatorios", "relatorios", "chart-bar"),
        ],
    ),
    (
        "Comercial",
        &[
            FUNIL,
            daqui("Revendas e clientes", "revendas", "building"),
            PRODUTOS,
            FATURAMENTO,
            PROJETOS,
            item("Orçamentos", "/comercial/orcamentos", "orcamentos", "document"),
        ],
    ),
    (
        "Financeiro",
        &[
            RECEITAS,
            DESPESAS,
            CAIXA,
            BOLETOS,
        ],
    ),
    (
        "Desenvolvimento",
        &[
            TAREFAS,
            AGENDA,
            MANUTENCAO,
            MONITOR,
        ],
    ),
    (
        "Sistema",
        &[
            item("Cadastros", "/cadastros-auxiliares", "financeiro", "tag"),
            item("Usuários e permissões", "/usuarios", "usuarios", "users"),
            item("Auditoria", "/auditoria", "auditoria", "eye"),
            item("Configurações", "/secretario/configuracoes", "secretario", "settings"),
        ],
    ),
];

/// A barra de baixo do celular. O resto do menu mora no "Mais".
const ABAS: [Item; 4] = [
    item("Hoje", "/secretario", "secretario", "sun"),
    TAREFAS,
    AGENDA,
    item("Central IA", "/central-ia", "central_ia", "chat"),
];

#[derive(Debug, Serialize)]
pub struct Grupo {
    pub nome: &'static str,
    pub itens: Vec<Item>,
}

#[derive(Debug, Serialize)]
pub struct Menu {
    pub grupos: Vec<Grupo>,
    pub abas: Vec<Item>,
    /// Aonde a marca leva: o Centro de Controle, ou este quadro para quem não o tem.
    pub inicio: Option<&'static str>,
    pub conta: &'static str,
    /// O rodapé do sino: a tela em que os avisos se tratam.
    pub rodape: Option<Rodape>,
    /// A conta do telão não recebe aviso.
    pub sino: bool,
}

#[derive(Debug, Serialize)]
pub struct Rodape {
    pub rotulo: &'static str,
    pub caminho: &'static str,
    pub conta: bool,
}

/// Quem tem Acompanhamentos trata cada aviso lá.
fn acompanha(q: &Quem) -> bool {
    q.le("secretario")
}

pub fn menu(q: &Quem) -> Menu {
    let abre = |i: &Item| i.recurso.map_or(q.documentos, |r| q.le(r));
    // Sem as tarefas, a Agenda é a do AlfaMatriz.
    let onde = |i: Item| match i.tela {
        Some("agenda") if !q.ler => Item { caminho: Some("/agenda"), tela: None, ..i },
        _ => i,
    };
    let dos = |itens: &[Item]| itens.iter().copied().filter(abre).map(onde).collect::<Vec<_>>();
    Menu {
        grupos: GRUPOS
            .iter()
            .map(|(nome, itens)| Grupo { nome, itens: dos(itens) })
            .filter(|g| !g.itens.is_empty())
            .collect(),
        abas: dos(&ABAS),
        inicio: q.le("dashboard").then_some("/centro-controle"),
        conta: "/profile",
        rodape: if acompanha(q) {
            Some(Rodape {
                rotulo: "Tratar uma a uma em Acompanhamentos",
                caminho: "/secretario/acompanhamentos#notificacoes",
                conta: true,
            })
        } else {
            q.le("dashboard").then_some(Rodape {
                rotulo: "Ver tudo que exige ação",
                caminho: "/centro-controle",
                conta: false,
            })
        },
        sino: !q.exibicao,
    }
}

// ---- o sino ---------------------------------------------------------------------------------

/// Quantos a lista mostra.
const NO_PAINEL: u32 = 12;

#[derive(Debug, Serialize)]
pub struct Aviso {
    pub id: Id,
    pub icone: String,
    pub titulo: String,
    pub meta: Option<String>,
    pub tom: &'static str,
    pub em: Option<Instante>,
    pub lido: bool,
    /// Aonde o clique leva, no AlfaMatriz. Sem ele, o aviso se resolve neste quadro.
    pub caminho: Option<String>,
    pub tarefa: Option<Id>,
    /// O aviso pede a lista do que espera a pessoa.
    pub espera: bool,
    /// O aviso é da Agenda: abre neste dia.
    pub dia: Option<NaiveDate>,
}

#[derive(Debug, Serialize)]
pub struct Sino {
    pub nao_lidos: i64,
    /// O mais novo: passou do que a pessoa já viu, o sino chama.
    pub ultimo: Id,
    /// O mais novo que toca. Separado: um aviso mudo que chega depois não engole o som.
    pub ultimo_sonoro: Id,
    pub avisos: Vec<Aviso>,
}

/// O que muda no sino de cada pessoa: quantos não lidos e qual o mais novo.
pub type Sinos = BTreeMap<Id, (i64, Id)>;

/// O endereço gravado aponta para esta tela do AlfaMatriz? Devolve o que vem depois do `?`.
fn na_tela<'a>(rota: &'a str, tela: &str) -> Option<&'a str> {
    let caminho = match rota.split_once("://") {
        Some((_, resto)) => resto.find('/').map_or("/", |i| &resto[i..]),
        None => rota,
    };
    let caminho = caminho.split('#').next().unwrap_or_default();
    let (caminho, consulta) = caminho.split_once('?').unwrap_or((caminho, ""));
    (caminho.trim_end_matches('/') == tela).then_some(consulta)
}

fn no_quadro(rota: &str) -> Option<&str> {
    na_tela(rota, "/tarefas")
}

fn na_agenda(rota: &str) -> Option<NaiveDate> {
    na_tela(rota, "/agenda")?.split('&').find_map(|p| p.strip_prefix("em=")?.parse().ok())
}

impl Banco {
    /// Só o índice é lido, e só quando há alguém com a tela aberta.
    pub async fn sinos(&self) -> sqlx::Result<Sinos> {
        sqlx::query(
            "SELECT destinatario_id, COUNT(*) - COUNT(lida_em) AS nao_lidos, MAX(id) AS ultimo
               FROM notificacoes GROUP BY destinatario_id",
        )
        .fetch_all(self.pool())
        .await?
        .iter()
        .map(|l| Ok((l.try_get("destinatario_id")?, (l.try_get("nao_lidos")?, l.try_get("ultimo")?))))
        .collect()
    }

    pub async fn sino(&self, quem: &Quem) -> sqlx::Result<Sino> {
        let n = sqlx::query(
            "SELECT COUNT(*) - COUNT(lida_em) AS nao_lidos, CAST(COALESCE(MAX(id), 0) AS UNSIGNED) AS ultimo,
                    CAST(COALESCE(MAX(IF(sonora = 1, id, 0)), 0) AS UNSIGNED) AS ultimo_sonoro
               FROM notificacoes WHERE destinatario_id = ?",
        )
        .bind(quem.id)
        .fetch_one(self.pool())
        .await?;
        let avisos = sqlx::query(
            "SELECT id, nivel, icone, titulo, meta, rota, tarefa_id, lida_em IS NOT NULL AS lido, created_at
               FROM notificacoes WHERE destinatario_id = ? ORDER BY id DESC LIMIT ?",
        )
        .bind(quem.id)
        .bind(NO_PAINEL)
        .fetch_all(self.pool())
        .await?
        .iter()
        .map(|l| {
            let id: Id = l.try_get("id")?;
            let rota: Option<String> = l.try_get("rota")?;
            let aqui = rota.as_deref().and_then(no_quadro).filter(|_| !acompanha(quem));
            let dia = rota.as_deref().and_then(na_agenda).filter(|_| !acompanha(quem) && quem.agenda.ler);
            Ok(Aviso {
                id,
                icone: l.try_get("icone")?,
                titulo: l.try_get("titulo")?,
                meta: l.try_get::<Option<String>, _>("meta")?.filter(|m| !m.is_empty()),
                tom: match l.try_get::<String, _>("nivel")?.as_str() {
                    "critico" => "crit",
                    "atencao" => "warn",
                    _ => "brand",
                },
                em: quando(l, "created_at")?,
                lido: l.try_get::<i64, _>("lido")? != 0,
                caminho: if acompanha(quem) {
                    Some(format!("/secretario/acompanhamentos?notificacao={id}#notificacoes"))
                } else if aqui.is_none() && dia.is_none() {
                    // O AlfaMatriz dá por lido e leva ao lugar certo.
                    Some(format!("/notificacoes/{id}/abrir"))
                } else {
                    None
                },
                tarefa: if aqui.is_some() { l.try_get("tarefa_id")? } else { None },
                espera: aqui.is_some_and(|c| c.split('&').any(|p| p == "esperando=1")),
                dia,
            })
        })
        .collect::<sqlx::Result<_>>()?;
        Ok(Sino {
            nao_lidos: n.try_get("nao_lidos")?,
            ultimo: n.try_get("ultimo")?,
            ultimo_sonoro: n.try_get("ultimo_sonoro")?,
            avisos,
        })
    }

    /// Dá por lido um aviso, ou todos. Só os da própria pessoa. Devolve se o aviso existe.
    pub async fn dar_por_lido(&self, eu: Id, aviso: Option<Id>) -> sqlx::Result<bool> {
        let agora: NaiveDateTime = registro::agora();
        let um = aviso.map_or("", |_| " AND id = ?");
        let gravar = format!(
            "UPDATE notificacoes SET lida_em = ?, updated_at = ? WHERE destinatario_id = ? AND lida_em IS NULL{um}"
        );
        let mut q = sqlx::query(sqlx::AssertSqlSafe(gravar)).bind(agora).bind(agora).bind(eu);
        if let Some(id) = aviso {
            q = q.bind(id);
        }
        if q.execute(self.pool()).await?.rows_affected() > 0 || aviso.is_none() {
            return Ok(true);
        }
        // Já lido não é erro; de outra pessoa é como se não existisse.
        let achou: Option<i64> = sqlx::query_scalar("SELECT 1 FROM notificacoes WHERE id = ? AND destinatario_id = ?")
            .bind(aviso)
            .bind(eu)
            .fetch_optional(self.pool())
            .await?;
        Ok(achou.is_some())
    }
}

#[cfg(test)]
mod testes {
    use super::*;

    fn quem(le: &[&str]) -> Quem {
        Quem { id: 1, ler: true, leituras: le.iter().map(|r| (*r).to_owned()).collect(), ..Quem::default() }
    }

    fn rotulos(m: &Menu) -> Vec<(&str, Vec<&str>)> {
        m.grupos.iter().map(|g| (g.nome, g.itens.iter().map(|i| i.rotulo).collect())).collect()
    }

    #[test]
    fn so_aparece_a_porta_que_abre() {
        let m = menu(&quem(&["tarefas"]));
        assert_eq!(rotulos(&m), [("Comercial", vec!["Projetos"]), ("Desenvolvimento", vec!["Tarefas"])]);
        assert_eq!(m.abas.iter().map(|i| i.rotulo).collect::<Vec<_>>(), ["Tarefas"]);
        assert!(m.inicio.is_none() && m.rodape.is_none() && m.sino);

        // Documentos é por pasta, e não por permissão.
        let mut q = quem(&["tarefas", "secretario", "dashboard"]);
        assert!(!rotulos(&menu(&q))[0].1.contains(&"Documentos"));
        q.documentos = true;
        let m = menu(&q);
        assert!(rotulos(&m)[0].1.contains(&"Documentos"));
        assert_eq!(m.inicio, Some("/centro-controle"));
        assert!(m.rodape.unwrap().rotulo.contains("Acompanhamentos"));
        assert!(!menu(&Quem { exibicao: true, ..q }).sino);
    }

    #[test]
    fn reconhece_o_quadro_em_qualquer_endereco() {
        assert_eq!(no_quadro("https://velho.exemplo/tarefas?esperando=1#x"), Some("esperando=1"));
        assert_eq!(no_quadro("/tarefas/"), Some(""));
        assert_eq!(no_quadro("https://a.b/tarefas/12/ficha"), None);
        assert_eq!(no_quadro("https://a.b"), None);
        assert_eq!(no_quadro("/agenda?volta=/tarefas"), None);
        assert_eq!(na_agenda("https://a.b/agenda?em=2027-01-05"), "2027-01-05".parse().ok());
        assert_eq!(na_agenda("https://a.b/secretario/agenda?em=2027-01-05"), None);
        assert_eq!(na_agenda("/agenda?em=amanha"), None);
    }
}
