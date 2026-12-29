//! Quem está do outro lado. O login continua sendo o do AlfaMatriz: aqui só se confere o
//! cookie dele, na mesma tabela `sessions` que o Laravel usa. Não há senha neste programa.

use std::collections::BTreeSet;
use std::sync::LazyLock;

use aes::cipher::{BlockDecryptMut, BlockEncryptMut, KeyIvInit, block_padding::Pkcs7};
use base64::Engine;
use base64::engine::general_purpose::STANDARD as B64;
use chrono::Utc;
use hmac::{Hmac, Mac};
use serde::{Deserialize, Serialize};
use sha1::Sha1;
use sha2::Sha256;
use sqlx::{MySqlPool, Row};

use crate::dominio::Id;

type Resultado<T> = Result<T, String>;

/// A única conta que vê e grava o link da conversa do T3 nas tarefas (T-942). Do mesmo `.env`,
/// com o mesmo valor de fábrica do `config/services.php`.
static CONTA_DO_T3: LazyLock<String> =
    LazyLock::new(|| std::env::var("T3_CONTA").unwrap_or_else(|_| "rossinidesouza06@gmail.com".into()).to_lowercase());

/// Como o Laravel guarda a sessão. Vem do mesmo `.env`.
#[derive(Clone)]
pub struct Chaveiro {
    chave: Vec<u8>,
    cookie: String,
    pub minutos: i64,
    /// O nome que a tela mostra em vez de um endereço cru.
    pub url: String,
}

/// O que a pessoa pode na Agenda, que tem permissão própria.
#[derive(Debug, Clone, Copy, Default, PartialEq, Serialize)]
pub struct NaAgenda {
    pub ler: bool,
    pub incluir: bool,
    pub editar: bool,
}

/// O que a pessoa pode no Monitor. As assinaturas da Hostinger têm porta própria.
#[derive(Debug, Clone, Copy, Default, PartialEq, Serialize)]
pub struct NoMonitor {
    pub ler: bool,
    pub exportar: bool,
    pub hostinger: bool,
}

/// O que a pessoa pode na Manutenção. Editar é mexer no que o vigia ignora.
#[derive(Debug, Clone, Copy, Default, PartialEq, Serialize)]
pub struct NaManutencao {
    pub ler: bool,
    pub editar: bool,
}

/// O que a pessoa pode no Funil de Vendas.
#[derive(Debug, Clone, Copy, Default, PartialEq, Serialize)]
pub struct NoFunil {
    pub ler: bool,
    pub incluir: bool,
    pub editar: bool,
    pub excluir: bool,
    /// Quem vende e não tem o painel financeiro vê só os leads que são dele.
    pub so_os_meus: bool,
}

/// O que a pessoa pode em Revendas.
#[derive(Debug, Clone, Copy, Default, PartialEq, Serialize)]
pub struct EmRevendas {
    pub ler: bool,
    pub incluir: bool,
    pub editar: bool,
    pub excluir: bool,
}

/// O que a pessoa pode em Produtos: o catálogo, os preços de atacado e os sistemas internos.
#[derive(Debug, Clone, Copy, Default, PartialEq, Serialize)]
pub struct EmProdutos {
    pub ler: bool,
    pub incluir: bool,
    pub editar: bool,
    pub excluir: bool,
    /// Quem mexeu no quê: só para quem vê a Auditoria.
    pub historico: bool,
}

/// O que a pessoa pode no Faturamento.
#[derive(Debug, Clone, Copy, Default, PartialEq, Serialize)]
pub struct NoFaturamento {
    pub ler: bool,
    /// Gerar as cobranças do mês.
    pub gerar: bool,
    /// Levar a planilha embora.
    pub exportar: bool,
    /// Abrir a cobrança em Receitas.
    pub cobrancas: bool,
    /// Escolher quem é cobrado, em Cobrança de revendas.
    pub regras: bool,
}

/// O que a pessoa pode em Despesas.
#[derive(Debug, Clone, Copy, Default, PartialEq, Serialize)]
pub struct EmDespesas {
    pub ler: bool,
    pub incluir: bool,
    /// Mudar, pagar, desfazer, cancelar, pausar e lançar o mês.
    pub editar: bool,
    pub excluir: bool,
    /// Levar embora a nota e o boleto anexados.
    pub baixar: bool,
    /// Quem mexeu no quê: só para quem vê a Auditoria.
    pub historico: bool,
}

/// O que a pessoa pode no Caixa.
#[derive(Debug, Clone, Copy, Default, PartialEq, Serialize)]
pub struct NoCaixa {
    pub ler: bool,
    pub incluir: bool,
    /// Mudar e desativar a conta, e acertar o saldo.
    pub editar: bool,
    /// Remover a conta e desfazer o acerto.
    pub excluir: bool,
    /// Quem mexeu no quê: só para quem vê a Auditoria.
    pub historico: bool,
}

/// O que a pessoa pode na Cobrança de revendas.
#[derive(Debug, Clone, Copy, Default, PartialEq, Serialize)]
pub struct EmBoletos {
    pub ler: bool,
    /// Mudar os dados do boleto, o preço e quem é cobrado, e conferir um boleto.
    pub editar: bool,
    pub emitir: bool,
}

/// O que a pessoa pode em Receitas.
#[derive(Debug, Clone, Copy, Default, PartialEq, Serialize)]
pub struct EmReceitas {
    pub ler: bool,
    pub incluir: bool,
    /// Mudar, receber, desfazer e cancelar.
    pub editar: bool,
    pub excluir: bool,
    /// Levar embora a nota e o boleto anexados.
    pub baixar: bool,
    /// Quem mexeu no quê: só para quem vê a Auditoria.
    pub historico: bool,
    /// Emitir boleto, em Cobrança de revendas.
    pub boletos: bool,
}

/// O que a pessoa pode em Clientes. As licenças têm permissão própria.
#[derive(Debug, Clone, Copy, Default, PartialEq, Serialize)]
pub struct EmClientes {
    pub ler: bool,
    pub incluir: bool,
    pub editar: bool,
    pub excluir: bool,
    /// Liberar e renovar a licença.
    pub liberar: bool,
    /// Suspender e reativar o acesso.
    pub suspender: bool,
}

/// A pessoa ligada e o que ela pode, como `User::canPermissao`.
#[derive(Debug, Clone, Default, PartialEq, Serialize)]
pub struct Quem {
    pub id: Id,
    pub nome: String,
    pub email: String,
    pub ler: bool,
    pub incluir: bool,
    pub editar: bool,
    pub excluir: bool,
    /// Faz triagem: define prioridade, responsável e ordem, e move livremente.
    pub triar: bool,
    pub admin: bool,
    /// Conta de painel na parede: não sai por ficar parada.
    pub exibicao: bool,
    pub agenda: NaAgenda,
    pub monitor: NoMonitor,
    pub manutencao: NaManutencao,
    pub funil: NoFunil,
    pub revendas: EmRevendas,
    pub clientes: EmClientes,
    pub produtos: EmProdutos,
    pub faturamento: NoFaturamento,
    pub receitas: EmReceitas,
    pub despesas: EmDespesas,
    pub caixa: NoCaixa,
    pub boletos: EmBoletos,
    /// Tudo o que pode ler no AlfaMatriz: é o que monta o menu.
    #[serde(skip)]
    pub leituras: BTreeSet<String>,
    /// Tem ao menos uma pasta de documentos, dela ou compartilhada.
    #[serde(skip)]
    pub documentos: bool,
    #[serde(skip)]
    pub ip: Option<String>,
    #[serde(skip)]
    pub agente: String,
}

impl Quem {
    /// Os outros, administradores inclusive, não veem nem que o link existe.
    pub fn ve_conversas_do_t3(&self) -> bool {
        !self.email.is_empty() && self.email.to_lowercase() == *CONTA_DO_T3
    }

    pub fn le(&self, recurso: &str) -> bool {
        self.leituras.contains(recurso)
    }

    /// Tem ao menos uma das telas daqui. A Agenda não conta sozinha: ela mostra prazos de tarefas.
    pub fn entra(&self) -> bool {
        self.ler || self.funil.ler || self.monitor.ler || self.manutencao.ler || self.produtos.ler || self.faturamento.ler || self.receitas.ler || self.despesas.ler || self.caixa.ler || self.boletos.ler || self.ve_a_carteira()
    }

    /// Revendas e Clientes são duas abas da mesma tela: uma delas basta para abrir.
    pub fn ve_a_carteira(&self) -> bool {
        self.revendas.ler || self.clientes.ler
    }

    /// Transformar um compromisso da Agenda em tarefa mexe nas duas telas.
    pub fn vira_compromisso(&self) -> bool {
        self.incluir && self.agenda.editar
    }
}

#[derive(Debug, Clone)]
pub struct Sessao {
    pub id: String,
    pub quem: Quem,
    /// O que prova que o pedido de gravar partiu da nossa tela, e não de outro site.
    pub token: String,
}

fn slug(nome: &str) -> String {
    let mut s = String::new();
    for c in nome.to_lowercase().chars() {
        if c.is_ascii_alphanumeric() {
            s.push(c);
        } else if !s.is_empty() && !s.ends_with('-') {
            s.push('-');
        }
    }
    s.trim_end_matches('-').to_owned()
}

impl Chaveiro {
    /// `ler` devolve o valor de uma variável do `.env` do AlfaMatriz.
    pub fn do_ambiente(ler: impl Fn(&str) -> Option<String>) -> Resultado<Self> {
        let ler = |n: &str| ler(n).map(|v| v.trim().to_owned()).filter(|v| !v.is_empty());
        if ler("SESSION_DRIVER").is_some_and(|d| d != "database") {
            return Err("SESSION_DRIVER precisa ser «database»: é nela que o login é conferido.".into());
        }
        if ler("SESSION_ENCRYPT").is_some_and(|e| e == "true" || e == "1") {
            return Err("SESSION_ENCRYPT ligado não é entendido aqui.".into());
        }
        let chave = ler("APP_KEY").ok_or("Falta APP_KEY.")?;
        let chave = B64.decode(chave.strip_prefix("base64:").unwrap_or(&chave)).map_err(|_| "APP_KEY inválida.")?;
        if chave.len() != 32 {
            return Err("APP_KEY precisa ter 32 bytes (AES-256-CBC).".into());
        }
        let app = ler("APP_NAME").unwrap_or_else(|| "laravel".into());
        Ok(Chaveiro {
            chave,
            cookie: ler("SESSION_COOKIE").unwrap_or_else(|| format!("{}-session", slug(&app))),
            minutos: ler("SESSION_LIFETIME").and_then(|m| m.parse().ok()).unwrap_or(120),
            url: ler("APP_URL").unwrap_or_default().trim_end_matches('/').to_owned(),
        })
    }

    pub fn nome_do_cookie(&self) -> &str {
        &self.cookie
    }

    fn assinatura(&self, texto: &[u8]) -> Hmac<Sha256> {
        let mut m = Hmac::<Sha256>::new_from_slice(&self.chave).expect("HMAC aceita chave de qualquer tamanho");
        m.update(texto);
        m
    }

    /// Abre o que o `Crypt::encryptString` do Laravel fechou: um cookie, ou a chave de um sistema.
    pub fn decifrar(&self, fechado: impl AsRef<[u8]>) -> Option<String> {
        #[derive(Deserialize)]
        struct Envelope {
            iv: String,
            value: String,
            mac: String,
        }
        let e: Envelope = serde_json::from_slice(&B64.decode(fechado).ok()?).ok()?;
        let mac = de_hex(&e.mac)?;
        self.assinatura(format!("{}{}", e.iv, e.value).as_bytes()).verify_slice(&mac).ok()?;

        let iv: [u8; 16] = B64.decode(&e.iv).ok()?.try_into().ok()?;
        let cifrado = B64.decode(&e.value).ok()?;
        let claro = cbc::Decryptor::<aes::Aes256>::new_from_slices(&self.chave, &iv)
            .ok()?
            .decrypt_padded_vec_mut::<Pkcs7>(&cifrado)
            .ok()?;
        String::from_utf8(claro).ok()
    }

    /// Fecha como o `Crypt::encryptString` do Laravel, para o PHP abrir com a mesma chave.
    pub fn cifrar(&self, claro: &str) -> Option<String> {
        let mut iv = [0u8; 16];
        crate::certificados::cripto().secure_random.fill(&mut iv).ok()?;
        self.cifrar_com(claro, iv)
    }

    fn cifrar_com(&self, claro: &str, iv: [u8; 16]) -> Option<String> {
        let v = cbc::Encryptor::<aes::Aes256>::new_from_slices(&self.chave, &iv).ok()?.encrypt_padded_vec_mut::<Pkcs7>(claro.as_bytes());
        let (iv, v) = (B64.encode(iv), B64.encode(v));
        let mac: String =
            self.assinatura(format!("{iv}{v}").as_bytes()).finalize().into_bytes().iter().map(|b| format!("{b:02x}")).collect();
        Some(B64.encode(serde_json::json!({"iv": iv, "value": v, "mac": mac, "tag": ""}).to_string()))
    }

    /// O número da sessão dentro do cookie, se foi mesmo o AlfaMatriz que o escreveu.
    pub fn abrir(&self, cabecalho: &str) -> Option<String> {
        let valor = cabecalho
            .split(';')
            .filter_map(|p| p.trim().split_once('='))
            .find(|(nome, _)| *nome == self.cookie)?
            .1;
        let claro = self.decifrar(sem_porcento(valor)?)?;

        // O começo amarra o valor ao nome do cookie: um não serve no lugar do outro.
        let (prefixo, id) = claro.split_once('|')?;
        let mut m = Hmac::<Sha1>::new_from_slice(&self.chave).ok()?;
        m.update(format!("{}v2", self.cookie).as_bytes());
        m.verify_slice(&de_hex(prefixo)?).ok()?;
        (id.len() == 40 && id.bytes().all(|b| b.is_ascii_alphanumeric())).then(|| id.to_owned())
    }

    /// A sessão deste cookie, se ainda vale e se a conta entra no quadro.
    pub async fn quem(
        &self,
        pool: &MySqlPool,
        cookie: &str,
        ip: Option<String>,
        agente: String,
    ) -> sqlx::Result<Option<Sessao>> {
        let Some(id) = self.abrir(cookie) else { return Ok(None) };
        self.pela_sessao(pool, id, ip, agente).await
    }

    pub async fn pela_sessao(
        &self,
        pool: &MySqlPool,
        id: String,
        ip: Option<String>,
        agente: String,
    ) -> sqlx::Result<Option<Sessao>> {
        let agora = Utc::now().timestamp();
        let Some(l) = sqlx::query(
            "SELECT s.payload, s.last_activity, u.id, u.name, u.email,
                    EXISTS (SELECT 1 FROM documento_pastas p WHERE p.user_id = u.id)
                    OR EXISTS (SELECT 1 FROM documento_pasta_acessos a WHERE a.user_id = u.id) AS documentos
               FROM sessions s JOIN users u ON u.id = s.user_id
              WHERE s.id = ? AND s.last_activity >= ? AND u.ativo = 1 AND u.deleted_at IS NULL
                AND u.revenda_id IS NULL AND u.primeiro_acesso = 0",
        )
        .bind(&id)
        .bind(agora - self.minutos * 60)
        .fetch_optional(pool)
        .await?
        else {
            return Ok(None);
        };
        let Some(token) = token_da_sessao(&l.try_get::<String, _>("payload")?) else { return Ok(None) };

        let mut quem = Quem {
            id: l.try_get("id")?,
            nome: l.try_get("name")?,
            email: l.try_get("email")?,
            documentos: l.try_get::<i64, _>("documentos")? != 0,
            ip,
            agente,
            ..Quem::default()
        };
        permissoes(pool, &mut quem).await?;

        // Quem está com o quadro aberto está usando o sistema. Uma gravação por minuto basta.
        if agora - i64::from(l.try_get::<i32, _>("last_activity")?) >= 60 {
            sqlx::query("UPDATE sessions SET last_activity = ? WHERE id = ? AND last_activity < ?")
                .bind(agora)
                .bind(&id)
                .bind(agora)
                .execute(pool)
                .await?;
        }
        Ok(Some(Sessao { id, quem, token }))
    }
}

async fn permissoes(pool: &MySqlPool, quem: &mut Quem) -> sqlx::Result<()> {
    for l in sqlx::query(
        "SELECT pf.slug, pf.nao_expira_por_ociosidade AS exibicao, p.recurso, pp.ler, pp.incluir, pp.editar, pp.excluir, pp.imprimir
           FROM perfil_user pu JOIN perfis pf ON pf.id = pu.perfil_id
           LEFT JOIN perfil_permissao pp ON pp.perfil_id = pf.id
           LEFT JOIN permissoes p ON p.id = pp.permissao_id
          WHERE pu.user_id = ?",
    )
    .bind(quem.id)
    .fetch_all(pool)
    .await?
    {
        quem.admin |= l.try_get::<String, _>("slug")? == "admin";
        quem.exibicao |= l.try_get::<bool, _>("exibicao")?;
        let pode = |coluna: &str| -> sqlx::Result<bool> {
            Ok(l.try_get::<Option<bool>, _>(coluna)?.unwrap_or(false))
        };
        let recurso = l.try_get::<Option<String>, _>("recurso")?;
        if let Some(r) = &recurso
            && pode("ler")?
        {
            quem.leituras.insert(r.clone());
        }
        match recurso.as_deref() {
            Some("tarefas") => {
                quem.ler |= pode("ler")?;
                quem.incluir |= pode("incluir")?;
                quem.editar |= pode("editar")?;
                quem.excluir |= pode("excluir")?;
            }
            Some("tarefas_triagem") => quem.triar |= pode("incluir")?,
            Some("agenda") => {
                quem.agenda.ler |= pode("ler")?;
                quem.agenda.incluir |= pode("incluir")?;
                quem.agenda.editar |= pode("editar")?;
            }
            Some("monitor") => {
                quem.monitor.ler |= pode("ler")?;
                quem.monitor.exportar |= pode("imprimir")?;
            }
            Some("manutencao") => {
                quem.manutencao.ler |= pode("ler")?;
                quem.manutencao.editar |= pode("editar")?;
            }
            Some("leads") => {
                quem.funil.ler |= pode("ler")?;
                quem.funil.incluir |= pode("incluir")?;
                quem.funil.editar |= pode("editar")?;
                quem.funil.excluir |= pode("excluir")?;
            }
            Some("revendas") => {
                quem.revendas.ler |= pode("ler")?;
                quem.revendas.incluir |= pode("incluir")?;
                quem.revendas.editar |= pode("editar")?;
                quem.revendas.excluir |= pode("excluir")?;
            }
            Some("clientes") => {
                quem.clientes.ler |= pode("ler")?;
                quem.clientes.incluir |= pode("incluir")?;
                quem.clientes.editar |= pode("editar")?;
                quem.clientes.excluir |= pode("excluir")?;
            }
            Some("sistemas") => {
                quem.produtos.ler |= pode("ler")?;
                quem.produtos.incluir |= pode("incluir")?;
                quem.produtos.editar |= pode("editar")?;
                quem.produtos.excluir |= pode("excluir")?;
            }
            Some("faturamento") => {
                quem.faturamento.ler |= pode("ler")?;
                quem.faturamento.gerar |= pode("incluir")?;
                quem.faturamento.exportar |= pode("imprimir")?;
            }
            Some("contas_pagar") => {
                quem.despesas.ler |= pode("ler")?;
                quem.despesas.incluir |= pode("incluir")?;
                quem.despesas.editar |= pode("editar")?;
                quem.despesas.excluir |= pode("excluir")?;
                quem.despesas.baixar |= pode("imprimir")?;
            }
            Some("financeiro") => {
                quem.caixa.ler |= pode("ler")?;
                quem.caixa.incluir |= pode("incluir")?;
                quem.caixa.editar |= pode("editar")?;
                quem.caixa.excluir |= pode("excluir")?;
            }
            Some("cobranca_revendas") => {
                quem.boletos.ler |= pode("ler")?;
                quem.boletos.editar |= pode("editar")?;
                quem.boletos.emitir |= pode("incluir")?;
            }
            Some("cobrancas") => {
                quem.receitas.ler |= pode("ler")?;
                quem.receitas.incluir |= pode("incluir")?;
                quem.receitas.editar |= pode("editar")?;
                quem.receitas.excluir |= pode("excluir")?;
                quem.receitas.baixar |= pode("imprimir")?;
            }
            Some("licencas") => {
                quem.clientes.liberar |= pode("incluir")?;
                quem.clientes.suspender |= pode("editar")?;
            }
            Some("monitor_hostinger") => quem.monitor.hostinger |= pode("ler")?,
            _ => {}
        }
    }
    quem.faturamento.cobrancas = quem.le("cobrancas");
    quem.faturamento.regras = quem.le("cobranca_revendas");
    quem.receitas.historico = quem.le("auditoria");
    quem.despesas.historico = quem.receitas.historico;
    quem.caixa.historico = quem.receitas.historico;
    quem.receitas.boletos = quem.le("cobranca_revendas");
    quem.produtos.historico = quem.le("auditoria");
    quem.funil.so_os_meus = !quem.le("dashboard");
    // Sem poder ler as tarefas não há o que fazer nelas, nem na Agenda daqui, que as mostra.
    if !quem.ler {
        (quem.incluir, quem.editar, quem.excluir, quem.triar) = (false, false, false, false);
        quem.agenda = NaAgenda::default();
    }
    Ok(())
}

/// O `_token` dentro da sessão gravada pelo PHP, sem precisar entender o resto dela.
fn token_da_sessao(payload: &str) -> Option<String> {
    let bytes = B64.decode(payload).ok()?;
    let texto = String::from_utf8_lossy(&bytes);
    let token = texto.split_once("s:6:\"_token\";s:40:\"")?.1.get(..40)?;
    token.bytes().all(|b| b.is_ascii_alphanumeric()).then(|| token.to_owned())
}

/// Comparação que leva o mesmo tempo acertando ou errando.
pub fn iguais(a: &str, b: &str) -> bool {
    a.len() == b.len() && a.bytes().zip(b.bytes()).fold(0, |d, (x, y)| d | (x ^ y)) == 0
}

fn de_hex(t: &str) -> Option<Vec<u8>> {
    if !t.len().is_multiple_of(2) || !t.is_ascii() {
        return None;
    }
    (0..t.len()).step_by(2).map(|i| u8::from_str_radix(&t[i..i + 2], 16).ok()).collect()
}

fn sem_porcento(t: &str) -> Option<Vec<u8>> {
    let mut saida = Vec::with_capacity(t.len());
    let b = t.as_bytes();
    let mut i = 0;
    while i < b.len() {
        if b[i] == b'%' {
            saida.push(u8::from_str_radix(t.get(i + 1..i + 3)?, 16).ok()?);
            i += 3;
        } else {
            saida.push(b[i]);
            i += 1;
        }
    }
    Some(saida)
}

#[cfg(test)]
mod testes {
    use super::*;

    fn chaveiro() -> Chaveiro {
        let chave = format!("base64:{}", B64.encode([7u8; 32]));
        Chaveiro::do_ambiente(|n| match n {
            "APP_KEY" => Some(chave.clone()),
            "APP_NAME" => Some("AlfaMatriz".into()),
            _ => None,
        })
        .unwrap()
    }

    fn hex(b: &[u8]) -> String {
        b.iter().map(|b| format!("{b:02x}")).collect()
    }

    /// Escreve um cookie como o Laravel escreve.
    fn cookie(c: &Chaveiro, nome_no_prefixo: &str, sessao: &str) -> String {
        let mut m = Hmac::<Sha1>::new_from_slice(&c.chave).unwrap();
        m.update(format!("{nome_no_prefixo}v2").as_bytes());
        let claro = format!("{}|{sessao}", hex(&m.finalize().into_bytes()));
        let iv = [3u8; 16];
        let valor = cbc::Encryptor::<aes::Aes256>::new_from_slices(&c.chave, &iv)
            .unwrap()
            .encrypt_padded_vec_mut::<Pkcs7>(claro.as_bytes());
        let (iv, valor) = (B64.encode(iv), B64.encode(valor));
        let mac = hex(&c.assinatura(format!("{iv}{valor}").as_bytes()).finalize().into_bytes());
        let json = serde_json::json!({"iv": iv, "value": valor, "mac": mac, "tag": ""}).to_string();
        B64.encode(json).replace('=', "%3D")
    }

    #[test]
    fn abre_o_cookie_do_laravel_e_recusa_o_que_foi_mexido() {
        let c = chaveiro();
        let id = "a".repeat(40);
        assert_eq!(c.nome_do_cookie(), "alfamatriz-session");
        let bom = cookie(&c, "alfamatriz-session", &id);
        assert_eq!(c.abrir(&format!("x=1; alfamatriz-session={bom}; y=2")), Some(id.clone()));

        // Cookie de outro nome, assinado pela mesma chave, não serve de sessão.
        assert_eq!(c.abrir(&format!("alfamatriz-session={}", cookie(&c, "XSRF-TOKEN", &id))), None);
        let mut mexido = B64.decode(bom.replace("%3D", "=")).unwrap();
        let meio = mexido.len() / 2;
        mexido[meio] ^= 1;
        assert_eq!(c.abrir(&format!("alfamatriz-session={}", B64.encode(mexido))), None);
        for lixo in ["", "alfamatriz-session=", "alfamatriz-session=%", "alfamatriz-session=%zz", "alfamatriz-session=e30="] {
            assert_eq!(c.abrir(lixo), None, "{lixo}");
        }
    }

    #[test]
    fn abre_a_chave_de_um_sistema() {
        let c = chaveiro();
        let fechada = c.cifrar("chave de mentira").unwrap();
        assert_eq!(c.decifrar(&fechada).as_deref(), Some("chave de mentira"));
        // Cada vez sai diferente: quem lê o banco não sabe que duas chaves são iguais.
        assert_ne!(c.cifrar("chave de mentira").unwrap(), fechada);
        assert_eq!(c.decifrar("texto solto"), None);
    }

    #[test]
    fn acha_o_token_no_meio_da_sessao() {
        let t = "Zz9".repeat(13) + "k";
        let sessao = format!("a:2:{{s:9:\"_previous\";a:0:{{}}s:6:\"_token\";s:40:\"{t}\";}}");
        assert_eq!(token_da_sessao(&B64.encode(sessao)), Some(t));
        assert_eq!(token_da_sessao(&B64.encode("a:0:{}")), None);
    }

    #[test]
    fn sem_o_que_precisa_nao_sobe() {
        assert!(Chaveiro::do_ambiente(|_| None).is_err());
        let k = format!("base64:{}", B64.encode([1u8; 32]));
        assert!(Chaveiro::do_ambiente(|n| match n {
            "APP_KEY" => Some(k.clone()),
            "SESSION_DRIVER" => Some("redis".into()),
            _ => None,
        }).is_err());
    }
}
