//! O que o painel da tarefa mostra além do card. Abre qualquer tarefa que não foi apagada:
//! do quadro, do arquivo ou do histórico.

use std::collections::HashSet;

use chrono::{NaiveDate, NaiveDateTime};
use serde::Serialize;
use serde_json::Value;
use sqlx::Row;

use crate::agenda::{Compromisso, reunioes};
use crate::banco::{Banco, Recorte, quando, texto};
use crate::conversa;
use crate::dominio::*;
use crate::sessao::Quem;

#[derive(Debug, Clone, Default, Serialize)]
pub struct Detalhe {
    pub tarefa: Option<Tarefa>,
    pub detalhes: Option<String>,
    pub pedido_por: Option<String>,
    /// Só vai para quem vê as conversas do T3; vazio quer dizer que ainda não há link.
    #[serde(skip_serializing_if = "Option::is_none")]
    pub conversa_t3: Option<String>,
    pub defeito_quem: Option<String>,
    pub defeito_quando: Option<NaiveDateTime>,
    pub duplicada_de: Option<Resumo>,
    pub duplicadas: Vec<Resumo>,
    pub subtarefas: Vec<Resumo>,
    pub itens: Vec<Item>,
    pub anexos: Vec<Anexo>,
    /// As imagens que vieram com a devolução.
    pub retorno_anexos: Vec<Id>,
    pub entregas: Vec<Entrega>,
    /// A entrega que vale nos portões; some quando a tarefa volta para a bancada.
    pub entrega_atual: Option<u32>,
    pub referencias: Vec<Referencia>,
    pub testes: Vec<Teste>,
    pub eventos: Vec<Evento>,
    pub combinados: Vec<Combinado>,
    /// Só quem participa (ou faz triagem) lê a conversa.
    pub conversa: bool,
    pub escreve: bool,
    pub novas: u32,
    pub comentarios: Vec<Comentario>,
    /// Os compromissos ligados a esta tarefa, para quem vê a Agenda.
    pub reunioes: Vec<Compromisso>,
}

#[derive(Debug, Clone, Serialize)]
pub struct Resumo {
    pub id: Id,
    pub titulo: String,
    pub etapa: Etapa,
    pub responsavel: Option<Id>,
}

#[derive(Debug, Clone, Serialize)]
pub struct Item {
    pub id: Id,
    pub texto: String,
    pub feito: bool,
}

#[derive(Debug, Clone, Serialize)]
pub struct Anexo {
    pub id: Id,
    pub nome: String,
    pub imagem: bool,
    pub miniatura: bool,
    pub tamanho: u32,
    pub autor: Option<Id>,
}

#[derive(Debug, Clone, Serialize)]
pub struct Entrega {
    pub numero: u32,
    pub por: Option<Id>,
    pub em: Instante,
    pub o_que_foi_feito: String,
    pub como_testar: String,
    pub pr_commits: Option<String>,
}

#[derive(Debug, Clone, Serialize)]
pub struct Referencia {
    pub pr: bool,
    /// "PR #12" ou os sete primeiros caracteres do commit.
    pub nome: String,
    pub titulo: String,
    pub url: Option<String>,
    pub autor: Option<String>,
    pub estado: Option<String>,
    pub branch: Option<String>,
}

#[derive(Debug, Clone, Serialize)]
pub struct Teste {
    pub aprovado: bool,
    pub por: Option<Id>,
    pub em: Instante,
    pub notas: Option<String>,
    /// É desta passagem pela etapa, e não de uma anterior.
    pub vale: bool,
}

#[derive(Debug, Clone, Serialize)]
pub struct Comentario {
    pub id: Id,
    pub autor: Option<Id>,
    pub texto: String,
    pub em: Instante,
    pub pergunta: bool,
    pub editado: bool,
}

#[derive(Debug, Clone, Serialize)]
pub struct Evento {
    pub etapa: String,
    pub em: Instante,
    pub por: Option<Id>,
    pub motivo: Option<String>,
    pub volta: bool,
}

/// Mudança do prazo combinado com o cliente, tirada da auditoria.
#[derive(Debug, Clone, Serialize)]
pub struct Combinado {
    pub em: Instante,
    pub por: String,
    pub de: Option<NaiveDate>,
    pub para: Option<NaiveDate>,
}

fn url_segura(url: Option<String>) -> Option<String> {
    url.filter(|u| {
        let u = u.to_ascii_lowercase();
        u.starts_with("https://") || u.starts_with("http://")
    })
}

/// A posição na esteira, para dizer "devolveu" em vez de "mandou".
fn posicao(chave: &str) -> Option<usize> {
    Etapa::da_chave(chave).and_then(|e| Etapa::TODAS.iter().position(|&x| x == e))
}

impl Banco {
    pub async fn detalhe(&self, id: Id, quem: &Quem) -> sqlx::Result<Option<Detalhe>> {
        let mut c = self.pool().acquire().await?;
        let Some(tarefa) = Self::cartoes(&mut c, &Recorte::Estas(vec![id])).await?.pop() else { return Ok(None) };
        let linha = sqlx::query(
            "SELECT detalhes, pedido_por, conversa_t3, defeito_quem, defeito_quando, duplicada_de_id,
                    CAST(retorno_anexo_ids AS CHAR) AS retorno_anexos
               FROM tarefas WHERE id = ?",
        )
        .bind(id)
        .fetch_one(&mut *c)
        .await?;

        let resumos = |onde: &'static str, valor: Option<Id>| {
            let mut q = sqlx::QueryBuilder::<sqlx::MySql>::new(
                "SELECT id, titulo, status, responsavel_id FROM tarefas WHERE deleted_at IS NULL AND ",
            );
            q.push(onde).push(" = ").push_bind(valor).push(" ORDER BY id");
            q
        };
        let mut listas = vec![];
        for (onde, valor) in [
            ("id", linha.try_get::<Option<Id>, _>("duplicada_de_id")?),
            ("duplicada_de_id", Some(id)),
            ("tarefa_pai_id", Some(id)),
        ] {
            let mut lista = vec![];
            for l in resumos(onde, valor).build().fetch_all(&mut *c).await? {
                let etapa: String = l.try_get("status")?;
                lista.push(Resumo {
                    id: l.try_get("id")?,
                    titulo: l.try_get("titulo")?,
                    etapa: Etapa::da_chave(&etapa).unwrap_or(Etapa::Aberta),
                    responsavel: l.try_get("responsavel_id")?,
                });
            }
            listas.push(lista);
        }
        let subtarefas = listas.pop().unwrap_or_default();
        let duplicadas = listas.pop().unwrap_or_default();
        let duplicada_de = listas.pop().and_then(|mut l| l.pop());

        let itens = sqlx::query("SELECT id, texto, feito FROM tarefa_itens WHERE tarefa_id = ? ORDER BY ordem, id")
            .bind(id)
            .fetch_all(&mut *c)
            .await?
            .iter()
            .map(|l| Ok(Item { id: l.try_get("id")?, texto: l.try_get("texto")?, feito: l.try_get("feito")? }))
            .collect::<sqlx::Result<Vec<_>>>()?;

        let anexos = sqlx::query(
            "SELECT id, nome_original, mime, caminho_miniatura IS NOT NULL AS miniatura, tamanho, autor_id
               FROM tarefa_anexos WHERE tarefa_id = ? ORDER BY created_at, id",
        )
        .bind(id)
        .fetch_all(&mut *c)
        .await?
        .iter()
        .map(|l| {
            Ok(Anexo {
                id: l.try_get("id")?,
                nome: l.try_get("nome_original")?,
                imagem: l.try_get::<Option<String>, _>("mime")?.is_some_and(|m| m.starts_with("image/")),
                miniatura: l.try_get::<i64, _>("miniatura")? != 0,
                tamanho: l.try_get("tamanho")?,
                autor: l.try_get("autor_id")?,
            })
        })
        .collect::<sqlx::Result<Vec<_>>>()?;

        let retorno_anexos: Vec<Id> = linha
            .try_get::<Option<String>, _>("retorno_anexos")?
            .filter(|_| tarefa.retorno.is_some())
            .and_then(|j| serde_json::from_str(&j).ok())
            .unwrap_or_default();

        let mut eventos = vec![];
        let mut passagem: Option<Id> = None;
        let mut ultima_bancada: Option<Id> = None;
        for l in sqlx::query(
            "SELECT id, de_status, para_status, entrou_em, saiu_em, user_id, motivo FROM tarefa_eventos
              WHERE tarefa_id = ? ORDER BY entrou_em, id",
        )
        .bind(id)
        .fetch_all(&mut *c)
        .await?
        {
            let evento: Id = l.try_get("id")?;
            let para: String = l.try_get("para_status")?;
            let de: Option<String> = l.try_get("de_status")?;
            if quando(&l, "saiu_em")?.is_none() {
                passagem = Some(evento);
            }
            if para == "em_desenvolvimento" {
                ultima_bancada = ultima_bancada.max(Some(evento));
            }
            eventos.push(Evento {
                etapa: rotulo_da_etapa(&para).to_owned(),
                em: quando(&l, "entrou_em")?.unwrap_or_default(),
                por: l.try_get("user_id")?,
                motivo: texto(&l, "motivo")?,
                volta: matches!((de.as_deref().and_then(posicao), posicao(&para)), (Some(d), Some(p)) if p < d),
            });
        }

        let mut entregas = vec![];
        let mut entrega_atual = None;
        for l in sqlx::query(
            "SELECT numero, user_id, tarefa_evento_id, created_at, o_que_foi_feito, como_testar, pr_commits
               FROM tarefa_entregas WHERE tarefa_id = ? ORDER BY numero",
        )
        .bind(id)
        .fetch_all(&mut *c)
        .await?
        {
            let numero = u32::from(l.try_get::<u16, _>("numero")?);
            let vale = tarefa.tipo.passa_pelos_portoes()
                && tarefa.etapa.e_portao()
                && (ultima_bancada.is_none() || l.try_get::<Option<Id>, _>("tarefa_evento_id")? > ultima_bancada);
            entrega_atual = vale.then_some(numero);
            entregas.push(Entrega {
                numero,
                por: l.try_get("user_id")?,
                em: quando(&l, "created_at")?.unwrap_or_default(),
                o_que_foi_feito: l.try_get("o_que_foi_feito")?,
                como_testar: l.try_get("como_testar")?,
                pr_commits: texto(&l, "pr_commits")?,
            });
        }

        // PR primeiro; dentro de cada tipo, o mexido por último.
        let referencias = sqlx::query(
            "SELECT tipo, chave, numero, titulo, url, autor_github, estado, branch FROM tarefa_referencias_git
              WHERE tarefa_id = ? ORDER BY tipo <> 'pr', updated_at DESC, id DESC",
        )
        .bind(id)
        .fetch_all(&mut *c)
        .await?
        .iter()
        .map(|l| {
            let pr = l.try_get::<String, _>("tipo")? == "pr";
            let chave: String = l.try_get("chave")?;
            Ok(Referencia {
                pr,
                nome: if pr {
                    format!("PR #{}", l.try_get::<Option<u32>, _>("numero")?.unwrap_or_default())
                } else {
                    chave.chars().take(7).collect()
                },
                titulo: l.try_get("titulo")?,
                url: url_segura(l.try_get("url")?),
                autor: texto(l, "autor_github")?,
                estado: texto(l, "estado")?,
                branch: texto(l, "branch")?,
            })
        })
        .collect::<sqlx::Result<Vec<_>>>()?;

        let testes = sqlx::query(
            "SELECT aprovado, user_id, tarefa_evento_id, created_at, notas FROM tarefa_relatorios_teste
              WHERE tarefa_id = ? ORDER BY id",
        )
        .bind(id)
        .fetch_all(&mut *c)
        .await?
        .iter()
        .map(|l| {
            Ok(Teste {
                aprovado: l.try_get("aprovado")?,
                por: l.try_get("user_id")?,
                em: quando(l, "created_at")?.unwrap_or_default(),
                notas: texto(l, "notas")?,
                vale: l.try_get::<Option<Id>, _>("tarefa_evento_id")? == passagem,
            })
        })
        .collect::<sqlx::Result<Vec<_>>>()?;

        let mut combinados = vec![];
        for l in sqlx::query(
            "SELECT usuario_nome, CAST(alteracoes AS CHAR) AS alteracoes, created_at FROM auditorias
              WHERE auditavel_type = 'App\\\\Models\\\\Tarefa' AND auditavel_id = ? AND acao = 'alterou' ORDER BY id",
        )
        .bind(id)
        .fetch_all(&mut *c)
        .await?
        {
            let dados = l.try_get::<Option<String>, _>("alteracoes")?.and_then(|j| serde_json::from_str::<Value>(&j).ok());
            let Some(mudou) = dados.as_ref().and_then(|d| d.get("combinado_para")) else { continue };
            let dia = |lado: &str| mudou[lado].as_str().and_then(|d| d.get(..10)?.parse().ok());
            combinados.push(Combinado {
                em: quando(&l, "created_at")?.unwrap_or_default(),
                por: l.try_get("usuario_nome")?,
                de: dia("de"),
                para: dia("para"),
            });
        }

        let acesso = conversa::acesso(&mut c, id, quem).await?;
        let reunioes = if quem.agenda.ler { reunioes(&mut c, id).await? } else { vec![] };
        let comentarios = if acesso.ler { conversa::comentarios(&mut c, id).await? } else { vec![] };
        let novas = if acesso.participa { conversa::novas(&mut c, id, quem.id).await? } else { 0 };

        Ok(Some(Detalhe {
            detalhes: texto(&linha, "detalhes")?,
            pedido_por: texto(&linha, "pedido_por")?,
            conversa_t3: if quem.ve_conversas_do_t3() { Some(texto(&linha, "conversa_t3")?.unwrap_or_default()) } else { None },
            defeito_quem: texto(&linha, "defeito_quem")?,
            defeito_quando: linha.try_get("defeito_quando")?,
            duplicada_de,
            duplicadas,
            subtarefas,
            itens,
            anexos,
            retorno_anexos,
            entregas,
            entrega_atual,
            referencias,
            testes,
            eventos,
            combinados,
            conversa: acesso.ler,
            escreve: acesso.escrever,
            novas,
            comentarios,
            reunioes,
            tarefa: Some(tarefa),
        }))
    }

    /// O que chegou do GitHub desde a última entrega, para já vir escrito no envio à revisão.
    pub async fn sugestao_de_pr(&self, id: Id) -> sqlx::Result<String> {
        let mut prs = vec![];
        let mut commits: Vec<String> = vec![];
        for l in sqlx::query(
            "SELECT tipo, chave, url, estado FROM tarefa_referencias_git g
              WHERE tarefa_id = ? AND updated_at >= COALESCE(
                (SELECT e.created_at FROM tarefa_entregas e WHERE e.tarefa_id = g.tarefa_id ORDER BY e.id DESC LIMIT 1),
                '1971-01-01')
              ORDER BY id",
        )
        .bind(id)
        .fetch_all(self.pool())
        .await?
        {
            let chave: String = l.try_get("chave")?;
            if l.try_get::<String, _>("tipo")? != "pr" {
                commits.push(chave.chars().take(7).collect());
            } else if l.try_get::<Option<String>, _>("estado")?.as_deref() != Some("fechado") {
                prs.push(url_segura(l.try_get("url")?).unwrap_or(chave));
            }
        }
        if !commits.is_empty() {
            prs.push(format!("Commits: {}", commits.join(", ")));
        }
        Ok(crate::registro::encurtar(&prs.join("\n"), 1997))
    }

    /// Tarefas em curso, inclusive arquivadas, que parecem o mesmo pedido.
    pub async fn parecidas(
        &self,
        titulo: &str,
        resumo: &str,
        sistema: Option<Id>,
        ignorar: Option<Id>,
    ) -> sqlx::Result<Vec<Parecida>> {
        let do_titulo = termos(titulo);
        if do_titulo.is_empty() {
            return Ok(vec![]);
        }
        let todos: HashSet<String> = do_titulo.iter().cloned().chain(termos(resumo)).collect();
        let minimo = do_titulo.len().min(2);
        let mut achadas = vec![];
        for l in sqlx::query(
            "SELECT id, titulo, resumo, status, prioridade, sistema_id, arquivada_em IS NOT NULL AS arquivada
               FROM tarefas WHERE deleted_at IS NULL AND status NOT IN ('concluida','cancelada')
              ORDER BY id DESC LIMIT 1000",
        )
        .fetch_all(self.pool())
        .await?
        {
            let id: Id = l.try_get("id")?;
            if Some(id) == ignorar {
                continue;
            }
            let dela: String = l.try_get("titulo")?;
            let titulo_dela = termos(&dela);
            let mut tudo_dela = titulo_dela.clone();
            tudo_dela.extend(termos(&l.try_get::<Option<String>, _>("resumo")?.unwrap_or_default()));
            if do_titulo.intersection(&tudo_dela).count() < minimo {
                continue;
            }
            let sistema_dela: Option<Id> = l.try_get("sistema_id")?;
            let pontos = 3 * do_titulo.intersection(&titulo_dela).count()
                + todos.intersection(&tudo_dela).count()
                + if sistema.is_some() && sistema_dela == sistema { 2 } else { 0 };
            achadas.push((
                pontos,
                Parecida {
                    id,
                    titulo: dela,
                    etapa: rotulo_da_etapa(&l.try_get::<String, _>("status")?).to_owned(),
                    prioridade: l.try_get("prioridade")?,
                    sistema: sistema_dela,
                    arquivada: l.try_get::<i64, _>("arquivada")? != 0,
                },
            ));
        }
        achadas.sort_by_key(|(pontos, p)| std::cmp::Reverse((*pontos, p.id)));
        Ok(achadas.into_iter().take(5).map(|(_, p)| p).collect())
    }
}

#[derive(Debug, Clone, Serialize)]
pub struct Parecida {
    pub id: Id,
    pub titulo: String,
    pub etapa: String,
    pub prioridade: String,
    pub sistema: Option<Id>,
    pub arquivada: bool,
}

const PALAVRAS_VAZIAS: &str = "a o e as os ao aos um uma uns umas de da do das dos em no na nos nas para pra pro por \
    pelo pela pelos pelas com sem que se ou mas mais menos muito muita como quando onde qual quais quem nao sim ja \
    ainda tambem so ser esta este estao isso isto essa esse aquele aquela seu sua seus suas ele ela eles elas nem tem \
    ter foi sao vai era entre sobre ate apos depois antes todo toda todos todas outro outra cada aqui ali agora tarefa \
    tarefas sistema tela erro erros bug problema corrigir correcao ajuste ajustar ajustes fazer criar melhoria \
    melhorar novo nova deve precisa";

/// As palavras que dizem do que se trata, sem acento, sem plural e só com o começo.
fn termos(texto: &str) -> HashSet<String> {
    let simples: String = texto
        .to_lowercase()
        .chars()
        .map(|c| match c {
            'á' | 'à' | 'â' | 'ã' | 'ä' => 'a',
            'é' | 'è' | 'ê' | 'ë' => 'e',
            'í' | 'ì' | 'î' | 'ï' => 'i',
            'ó' | 'ò' | 'ô' | 'õ' | 'ö' => 'o',
            'ú' | 'ù' | 'û' | 'ü' => 'u',
            'ç' => 'c',
            'ñ' => 'n',
            c => c,
        })
        .collect();
    simples
        .split(|c: char| !c.is_ascii_alphanumeric())
        .filter(|p| p.len() >= 3 && !p.bytes().all(|b| b.is_ascii_digit()))
        .filter(|p| !PALAVRAS_VAZIAS.split_whitespace().any(|v| v == *p))
        .map(|p| {
            let p = if p.len() > 4 { p.strip_suffix('s').unwrap_or(p) } else { p };
            p[..p.len().min(6)].to_owned()
        })
        .collect()
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn os_termos_ignoram_acento_plural_e_palavra_vazia() {
        let mut t: Vec<_> = termos("Corrigir a exportação dos relatórios de 2026").into_iter().collect();
        t.sort();
        assert_eq!(t, ["export", "relato"]);
        assert!(termos("de para o bug 123").is_empty());
    }

    #[test]
    fn so_abre_link_da_web() {
        assert!(url_segura(Some("javascript:alert(1)".into())).is_none());
        assert!(url_segura(Some("HTTPS://github.com/x".into())).is_some());
    }
}
