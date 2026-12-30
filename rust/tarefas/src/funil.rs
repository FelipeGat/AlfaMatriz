//! O Funil de Vendas: os leads em cada estágio, a conversa e os arquivos de cada um.
//! Espelha `LeadController`, `Lead::moverEstagio` e `Lead::converterParaCliente`.

use serde::{Deserialize, Serialize};
use sqlx::{MySql, MySqlConnection, QueryBuilder, Row};

use crate::acoes::{Acao, ArquivoPronto, Aviso, Erro, Feito, ate, limpo, presente, regra};
use crate::banco::{Banco, quando, texto};
use crate::documento;
use crate::dominio::{Id, Instante};
use crate::registro::{self, CLIENTE, Campos, LEAD, LEAD_ANEXO, LEAD_COMENTARIO, Valor};
use crate::sessao::Quem;

/// Chave, nome e cor. A ordem é a do quadro.
pub const ESTAGIOS: [(&str, &str, &str); 7] = [
    ("lead", "Lead", "accent"),
    ("qualificacao", "Qualificação", "accent"),
    ("proposta", "Proposta", "brand"),
    ("contrato", "Contrato", "brand"),
    ("implantacao", "Implantação", "brand"),
    (GANHO, "Cliente Ativo", "good"),
    (PERDIDO, "Perdido", "crit"),
];
pub const GANHO: &str = "cliente_ativo";
pub const PERDIDO: &str = "perdido";
pub const ORIGENS: [&str; 8] = ["Google", "Facebook", "Instagram", "Indicação", "Site", "WhatsApp", "Migração", "Outro"];
pub const INTERESSES: [(&str, &str); 6] = [
    ("saas", "Sistema (SaaS)"),
    ("site", "Site"),
    ("app", "App"),
    ("consultoria", "Consultoria"),
    ("marketing", "Marketing"),
    ("outro", "Outro"),
];
pub const MOTIVOS: [(&str, &str); 6] = [
    ("preco", "Preço"),
    ("concorrente", "Foi pra concorrente"),
    ("sem_retorno", "Sem retorno"),
    ("fora_do_momento", "Fora do momento"),
    ("nao_qualificado", "Não qualificado"),
    ("outro", "Outro"),
];

const SUMIU: Erro = Erro::NaoAchou("Este lead não existe mais.");

fn rotulo_do_estagio(chave: &str) -> Option<&'static str> {
    ESTAGIOS.iter().find(|e| e.0 == chave).map(|e| e.1)
}

#[derive(Debug, Clone, Default, Serialize)]
pub struct Lead {
    pub id: Id,
    pub nome: String,
    pub cpf_cnpj: Option<String>,
    pub email: Option<String>,
    pub telefone: Option<String>,
    pub revenda: Option<Id>,
    /// Vem junto porque a revenda pode já não estar entre as que se escolhe.
    pub revenda_nome: Option<String>,
    pub sistema: Option<Id>,
    pub interesse: String,
    pub origem: Option<String>,
    pub estagio: String,
    /// Desde quando está neste estágio.
    pub desde: Instante,
    /// Em centavos.
    pub valor: Option<i64>,
    pub motivo_perda: Option<String>,
    pub observacoes: Option<String>,
    pub proximo_passo: Option<String>,
    pub vendedor: Option<String>,
    pub cliente: Option<Id>,
    pub criado: Instante,
    pub comentarios: i64,
    pub anexos: i64,
    pub ultima_conversa: Option<Instante>,
}

#[derive(Debug, Clone, Serialize)]
pub struct Opcao {
    pub id: Id,
    pub nome: String,
}

/// O que a tela precisa para montar o quadro e os formulários.
#[derive(Debug, Serialize)]
pub struct Funil {
    /// Muda quando qualquer lead muda. A tela relê quando a que ela tem não é a de agora.
    pub marca: String,
    pub leads: Vec<Lead>,
    /// As ativas, que se pode escolher.
    pub revendas: Vec<Opcao>,
    pub estagios: Vec<Estagio>,
    pub origens: [&'static str; 8],
    pub interesses: [(&'static str, &'static str); 6],
    pub motivos: [(&'static str, &'static str); 6],
}

#[derive(Debug, Serialize)]
pub struct Estagio {
    pub chave: &'static str,
    pub rotulo: &'static str,
    pub cor: &'static str,
}

impl Funil {
    pub fn montar(marca: String, leads: Vec<Lead>, revendas: Vec<Opcao>) -> Self {
        Funil {
            marca,
            leads,
            revendas,
            estagios: ESTAGIOS.iter().map(|&(chave, rotulo, cor)| Estagio { chave, rotulo, cor }).collect(),
            origens: ORIGENS,
            interesses: INTERESSES,
            motivos: MOTIVOS,
        }
    }
}

/// O que só o painel aberto mostra. O mais novo primeiro.
#[derive(Debug, Default, Serialize)]
pub struct Historia {
    pub comentarios: Vec<Comentario>,
    pub anexos: Vec<Anexo>,
}

#[derive(Debug, Default, Serialize)]
pub struct Comentario {
    pub id: Id,
    pub autor: Option<String>,
    pub texto: String,
    pub em: Instante,
}

#[derive(Debug, Default, Serialize)]
pub struct Anexo {
    pub id: Id,
    pub nome: String,
    pub imagem: bool,
    pub tamanho: i64,
    pub autor: Option<String>,
    pub em: Instante,
}

/// Quem não tem o painel financeiro vê só a própria carteira.
fn da_carteira(q: &mut QueryBuilder<MySql>, quem: &Quem) {
    if quem.funil.so_os_meus {
        q.push(" AND l.vendedor_id = ").push_bind(quem.id);
    }
}

impl Banco {
    /// Feita do conteúdo, como a da Agenda: as datas do Laravel param no segundo.
    pub async fn marca_do_funil(&self) -> sqlx::Result<String> {
        sqlx::query_scalar(
            "SELECT CONCAT_WS('-',
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(CONCAT_WS('|', id, nome, COALESCE(cpf_cnpj, ''),
                   COALESCE(email, ''), COALESCE(telefone, ''), COALESCE(revenda_id, 0), COALESCE(sistema_id, 0), tipo_interesse,
                   COALESCE(origem, ''), estagio, COALESCE(estagio_atualizado_em, 0), COALESCE(valor_estimado, ''),
                   COALESCE(motivo_perda, ''), COALESCE(observacoes, ''), COALESCE(proximo_passo, ''),
                   COALESCE(vendedor_id, 0), COALESCE(cliente_id, 0)))), 0)) FROM leads WHERE deleted_at IS NULL),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(MAX(id), 0)) FROM lead_comentarios),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(MAX(id), 0)) FROM lead_anexos),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(CONCAT_WS('|', id, nome, ativo))), 0))
                  FROM revendas WHERE deleted_at IS NULL))",
        )
        .fetch_one(self.pool())
        .await
    }

    pub async fn funil(&self, quem: &Quem) -> sqlx::Result<Funil> {
        // Antes de ler: mudança que chegar no meio deixa a marca velha, e a tela lê de novo.
        let marca = self.marca_do_funil().await?;
        let mut q = QueryBuilder::<MySql>::new(
            "SELECT l.id, l.nome, l.cpf_cnpj, l.email, l.telefone, l.revenda_id, r.nome AS revenda_nome, l.sistema_id,
                    l.tipo_interesse, l.origem, l.estagio, COALESCE(l.estagio_atualizado_em, l.created_at) AS desde,
                    CAST(l.valor_estimado * 100 AS SIGNED) AS valor, l.motivo_perda, l.observacoes, l.proximo_passo,
                    u.name AS vendedor, l.cliente_id, l.created_at,
                    (SELECT COUNT(*) FROM lead_comentarios c WHERE c.lead_id = l.id) AS comentarios,
                    (SELECT MAX(c.created_at) FROM lead_comentarios c WHERE c.lead_id = l.id) AS ultima_conversa,
                    (SELECT COUNT(*) FROM lead_anexos a WHERE a.lead_id = l.id) AS anexos
               FROM leads l
               LEFT JOIN revendas r ON r.id = l.revenda_id AND r.deleted_at IS NULL
               LEFT JOIN users u ON u.id = l.vendedor_id AND u.deleted_at IS NULL
              WHERE l.deleted_at IS NULL",
        );
        da_carteira(&mut q, quem);
        q.push(" ORDER BY l.created_at DESC, l.id DESC");
        let leads = q
            .build()
            .fetch_all(self.pool())
            .await?
            .iter()
            .map(|l| {
                Ok(Lead {
                    id: l.try_get("id")?,
                    nome: l.try_get("nome")?,
                    cpf_cnpj: texto(l, "cpf_cnpj")?,
                    email: texto(l, "email")?,
                    telefone: texto(l, "telefone")?,
                    revenda: l.try_get("revenda_id")?,
                    revenda_nome: texto(l, "revenda_nome")?,
                    sistema: l.try_get("sistema_id")?,
                    interesse: l.try_get("tipo_interesse")?,
                    origem: texto(l, "origem")?,
                    estagio: l.try_get("estagio")?,
                    desde: quando(l, "desde")?.unwrap_or_default(),
                    valor: l.try_get("valor")?,
                    motivo_perda: texto(l, "motivo_perda")?,
                    observacoes: texto(l, "observacoes")?,
                    proximo_passo: texto(l, "proximo_passo")?,
                    vendedor: texto(l, "vendedor")?,
                    cliente: l.try_get("cliente_id")?,
                    criado: quando(l, "created_at")?.unwrap_or_default(),
                    comentarios: l.try_get("comentarios")?,
                    anexos: l.try_get("anexos")?,
                    ultima_conversa: quando(l, "ultima_conversa")?,
                })
            })
            .collect::<sqlx::Result<_>>()?;
        let revendas = sqlx::query("SELECT id, nome FROM revendas WHERE ativo = 1 AND deleted_at IS NULL ORDER BY nome, id")
            .fetch_all(self.pool())
            .await?
            .iter()
            .map(|l| Ok(Opcao { id: l.try_get("id")?, nome: l.try_get("nome")? }))
            .collect::<sqlx::Result<_>>()?;
        Ok(Funil::montar(marca, leads, revendas))
    }

    pub async fn historia_do_lead(&self, id: Id, quem: &Quem) -> Feito<Historia> {
        let mut c = self.pool().acquire().await?;
        meu(&mut c, id, quem).await?;
        let comentarios = sqlx::query(
            "SELECT c.id, u.name AS autor, c.texto, c.created_at FROM lead_comentarios c LEFT JOIN users u ON u.id = c.autor_id
              WHERE c.lead_id = ? ORDER BY c.created_at DESC, c.id DESC",
        )
        .bind(id)
        .fetch_all(&mut *c)
        .await?
        .iter()
        .map(|l| {
            Ok(Comentario {
                id: l.try_get("id")?,
                autor: texto(l, "autor")?,
                texto: l.try_get("texto")?,
                em: quando(l, "created_at")?.unwrap_or_default(),
            })
        })
        .collect::<sqlx::Result<_>>()?;
        let anexos = sqlx::query(
            "SELECT a.id, a.nome_original, a.mime, CAST(a.tamanho AS SIGNED) AS tamanho, u.name AS autor, a.created_at
               FROM lead_anexos a LEFT JOIN users u ON u.id = a.autor_id
              WHERE a.lead_id = ? ORDER BY a.created_at DESC, a.id DESC",
        )
        .bind(id)
        .fetch_all(&mut *c)
        .await?
        .iter()
        .map(|l| {
            Ok(Anexo {
                id: l.try_get("id")?,
                nome: l.try_get("nome_original")?,
                imagem: texto(l, "mime")?.is_some_and(|m| m.starts_with("image/")),
                tamanho: l.try_get("tamanho")?,
                autor: texto(l, "autor")?,
                em: quando(l, "created_at")?.unwrap_or_default(),
            })
        })
        .collect::<sqlx::Result<_>>()?;
        Ok(Historia { comentarios, anexos })
    }

    /// Caminho, tipo e nome do arquivo, se for de um lead que a pessoa vê.
    pub async fn arquivo_do_lead(&self, id: Id, quem: &Quem) -> sqlx::Result<Option<(String, Option<String>, String)>> {
        let mut q = QueryBuilder::<MySql>::new(
            "SELECT a.caminho, a.mime, a.nome_original FROM lead_anexos a
               JOIN leads l ON l.id = a.lead_id AND l.deleted_at IS NULL WHERE a.id = ",
        );
        q.push_bind(id);
        da_carteira(&mut q, quem);
        let achou = q.build().fetch_optional(self.pool()).await?;
        achou.map(|l| Ok((l.try_get("caminho")?, texto(&l, "mime")?, l.try_get("nome_original")?))).transpose()
    }
}

/// Existe e a pessoa pode mexer nele.
async fn meu(c: &mut MySqlConnection, id: Id, quem: &Quem) -> Feito<()> {
    let dono: Option<Option<Id>> = sqlx::query_scalar("SELECT vendedor_id FROM leads WHERE id = ? AND deleted_at IS NULL")
        .bind(id)
        .fetch_optional(c)
        .await?;
    match dono {
        None => Err(SUMIU),
        Some(dono) if quem.funil.so_os_meus && dono != Some(quem.id) => {
            Err(Erro::Proibido("Você só pode acessar os próprios leads.".into()))
        }
        Some(_) => Ok(()),
    }
}

/// O que a tela manda. Na criação, o que faltar fica vazio; na edição, o que faltar não muda.
#[derive(Debug, Default, Deserialize)]
#[serde(default)]
pub struct Dados {
    #[serde(deserialize_with = "presente")]
    nome: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    cpf_cnpj: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    email: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    telefone: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    revenda: Option<Option<Id>>,
    #[serde(deserialize_with = "presente")]
    sistema: Option<Option<Id>>,
    #[serde(deserialize_with = "presente")]
    interesse: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    origem: Option<Option<String>>,
    /// Em centavos.
    #[serde(deserialize_with = "presente")]
    valor: Option<Option<i64>>,
    #[serde(deserialize_with = "presente")]
    observacoes: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    proximo_passo: Option<Option<String>>,
}

impl Dados {
    /// Na criação todo campo conta, mesmo o que não veio.
    fn completos(self) -> Self {
        Dados {
            nome: self.nome.or(Some(None)),
            cpf_cnpj: self.cpf_cnpj.or(Some(None)),
            email: self.email.or(Some(None)),
            telefone: self.telefone.or(Some(None)),
            revenda: self.revenda.or(Some(None)),
            sistema: self.sistema.or(Some(None)),
            interesse: self.interesse.or(Some(None)),
            origem: self.origem.or(Some(None)),
            valor: self.valor.or(Some(None)),
            observacoes: self.observacoes.or(Some(None)),
            proximo_passo: self.proximo_passo.or(Some(None)),
        }
    }
}

#[derive(Debug, Deserialize)]
pub struct Mudanca {
    /// O estágio que a tela mostrava: se alguém já moveu, a mudança não passa por cima.
    de: String,
    para: String,
    motivo: Option<String>,
}

pub(crate) fn parece_email(e: &str) -> bool {
    e.split_once('@').is_some_and(|(antes, depois)| {
        !antes.is_empty()
            && !depois.contains('@')
            && !depois.starts_with(['.', '-'])
            && !depois.ends_with(['.', '-'])
            && !depois.is_empty()
    }) && !e.contains(char::is_whitespace)
}

/// Centavos viram o texto que a coluna decimal devolve.
pub(crate) fn dinheiro(centavos: Option<i64>) -> Feito<Valor> {
    match centavos {
        None => Ok(Valor::Nulo),
        Some(v) if v < 0 => regra("O valor não pode ser negativo."),
        Some(v) if v > 999_999_999_999 => regra("O valor é grande demais."),
        Some(v) => Ok(format!("{}.{:02}", v / 100, v % 100).into()),
    }
}

impl Acao {
    async fn colunas_do_lead(&mut self, d: Dados) -> Feito<Campos> {
        let mut campos: Campos = vec![];
        if let Some(nome) = d.nome {
            let Some(nome) = ate(nome, 255, "Nome")? else { return regra("Diga o nome do lead.") };
            campos.push(("nome", nome.into()));
        }
        if let Some(v) = d.cpf_cnpj {
            // O lead aceita qualquer texto, mas o CNPJ com letras vai limpo: é assim que o cliente nasce dele.
            let v = ate(v, 18, "CPF ou CNPJ")?.map(|v| documento::com_letras(&v).unwrap_or(v));
            campos.push(("cpf_cnpj", v.into()));
        }
        if let Some(v) = d.email {
            let v = ate(v, 255, "E-mail")?;
            if v.as_deref().is_some_and(|e| !parece_email(e)) {
                return regra("Este e-mail não parece válido.");
            }
            campos.push(("email", v.into()));
        }
        if let Some(v) = d.telefone {
            campos.push(("telefone", ate(v, 30, "Telefone")?.into()));
        }
        if let Some(v) = d.revenda {
            self.existe("revendas", v, "Esta revenda não existe mais.").await?;
            campos.push(("revenda_id", v.into()));
        }
        if let Some(v) = d.sistema {
            self.existe("sistemas", v, "Este sistema não existe mais.").await?;
            campos.push(("sistema_id", v.into()));
        }
        if let Some(v) = d.interesse {
            let Some(chave) = INTERESSES.iter().map(|i| i.0).find(|i| v.as_deref() == Some(i)) else {
                return regra("Escolha o interesse do lead.");
            };
            campos.push(("tipo_interesse", chave.into()));
        }
        if let Some(v) = d.origem {
            campos.push(("origem", ate(v, 255, "Origem")?.into()));
        }
        if let Some(v) = d.valor {
            campos.push(("valor_estimado", dinheiro(v)?));
        }
        if let Some(v) = d.observacoes {
            campos.push(("observacoes", ate(v, 10_000, "Observações")?.into()));
        }
        if let Some(v) = d.proximo_passo {
            campos.push(("proximo_passo", ate(v, 10_000, "Próximo passo")?.into()));
        }
        Ok(campos)
    }

    /// Todo lead nasce no primeiro estágio e é de quem o cadastrou.
    pub async fn criar_lead(&mut self, d: Dados) -> Feito<Id> {
        let mut campos = self.colunas_do_lead(d.completos()).await?;
        campos.push(("estagio", ESTAGIOS[0].0.into()));
        campos.push(("estagio_atualizado_em", self.agora.into()));
        campos.push(("vendedor_id", self.quem.id.into()));
        let quem = self.quem.clone();
        Ok(registro::inserir(self.conexao(), &quem, &LEAD, campos).await?)
    }

    /// Tranca o lead até a ação valer, e confere se a pessoa pode mexer nele.
    async fn trancar_lead(&mut self, id: Id) -> Feito<sqlx::mysql::MySqlRow> {
        let quem = self.quem.clone();
        let c = self.conexao();
        let l = sqlx::query(
            "SELECT nome, cpf_cnpj, email, telefone, revenda_id, sistema_id, tipo_interesse, estagio, cliente_id
               FROM leads WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
        )
        .bind(id)
        .fetch_optional(&mut *c)
        .await?
        .ok_or(SUMIU)?;
        meu(c, id, &quem).await?;
        Ok(l)
    }

    pub async fn mudar_lead(&mut self, id: Id, d: Dados) -> Feito<()> {
        self.trancar_lead(id).await?;
        let campos = self.colunas_do_lead(d).await?;
        self.gravar_lead(id, campos).await
    }

    async fn gravar_lead(&mut self, id: Id, campos: Campos) -> Feito<()> {
        let quem = self.quem.clone();
        registro::alterar(self.conexao(), &quem, &LEAD, id, campos).await?;
        Ok(())
    }

    /// Devolve a frase para a tela.
    pub async fn mover_lead(&mut self, id: Id, m: Mudanca) -> Feito<String> {
        let l = self.trancar_lead(id).await?;
        let nome: String = l.try_get("nome")?;
        let atual: String = l.try_get("estagio")?;
        let Some(rotulo) = rotulo_do_estagio(&m.para) else { return regra("Este estágio não existe.") };
        if atual != m.de {
            let onde = rotulo_do_estagio(&atual).unwrap_or("outro estágio");
            return regra(format!("Alguém já moveu este lead: ele está em {onde}."));
        }
        if m.para == atual {
            return regra(format!("Este lead já está em {rotulo}."));
        }
        let mut campos: Campos = vec![("estagio", m.para.clone().into()), ("estagio_atualizado_em", self.agora.into())];
        let motivo = if m.para == PERDIDO {
            let motivo = limpo(m.motivo).unwrap_or_default();
            let Some(motivo) = MOTIVOS.iter().map(|x| x.0).find(|x| *x == motivo) else {
                return regra("Diga por que o lead foi perdido.");
            };
            Some(motivo)
        } else {
            None
        };
        campos.push(("motivo_perda", motivo.into()));
        if m.para != GANHO {
            self.gravar_lead(id, campos).await?;
            return Ok(format!("Lead movido para {rotulo}."));
        }

        // Quem já tinha virado cliente e voltou para o funil continua sendo o mesmo cliente.
        let novo = l.try_get::<Option<Id>, _>("cliente_id")?.is_none();
        if novo {
            campos.push(("cliente_id", self.virar_cliente(&l).await?.into()));
        }
        self.gravar_lead(id, campos).await?;
        let aviso = Aviso::do_funil(format!("{nome} virou cliente"), format!("Fechado por {}", self.quem.nome));
        for para in self.quem_ve_o_comercial().await? {
            self.avisar(Some(para), &aviso).await?;
        }
        Ok(if novo { format!("{nome} convertido em cliente!") } else { format!("Lead movido para {rotulo}.") })
    }

    async fn virar_cliente(&mut self, l: &sqlx::mysql::MySqlRow) -> Feito<Id> {
        let nome: String = l.try_get("nome")?;
        let quem = self.quem.clone();
        let hoje = self.agora.date();
        let campos: Campos = vec![
            ("revenda_id", l.try_get::<Option<Id>, _>("revenda_id")?.into()),
            ("nome", nome.clone().into()),
            ("razao_social", nome.into()),
            ("cpf_cnpj", l.try_get::<Option<String>, _>("cpf_cnpj")?.map(|v| documento::com_letras(&v).unwrap_or(v)).into()),
            ("tipo_pessoa", "PJ".into()),
            ("ativo", true.into()),
            ("data_cadastro", hoje.into()),
        ];
        let c = self.conexao();
        let cliente = registro::inserir(c, &quem, &CLIENTE, campos).await?;
        if let Some(email) = texto(l, "email")? {
            let campos = vec![
                ("cliente_id", cliente.into()),
                ("email", email.into()),
                ("principal", true.into()),
                ("financeiro", true.into()),
            ];
            registro::inserir_sem_auditoria(c, "cliente_emails", campos).await?;
        }
        if let Some(telefone) = texto(l, "telefone")? {
            let campos = vec![("cliente_id", cliente.into()), ("telefone", telefone.into()), ("principal", true.into())];
            registro::inserir_sem_auditoria(c, "cliente_telefones", campos).await?;
        }
        let sistema: Option<Id> = l.try_get("sistema_id")?;
        if let Some(sistema) = sistema
            && l.try_get::<String, _>("tipo_interesse")? == "saas"
        {
            // Sem as datas de gravação, como o vínculo feito pelo Laravel.
            sqlx::query("INSERT INTO cliente_sistema (cliente_id, sistema_id, ativo, ativado_em) VALUES (?, ?, 1, ?)")
                .bind(cliente)
                .bind(sistema)
                .bind(hoje)
                .execute(c)
                .await?;
        }
        Ok(cliente)
    }

    async fn quem_ve_o_comercial(&mut self) -> sqlx::Result<Vec<Id>> {
        sqlx::query_scalar(
            "SELECT DISTINCT u.id FROM users u
               JOIN perfil_user pu ON pu.user_id = u.id
               JOIN perfil_permissao pp ON pp.perfil_id = pu.perfil_id AND pp.ler = 1
               JOIN permissoes p ON p.id = pp.permissao_id AND p.recurso = 'dashboard_comercial'
              WHERE u.ativo = 1 AND u.deleted_at IS NULL AND u.revenda_id IS NULL ORDER BY u.id",
        )
        .fetch_all(self.conexao())
        .await
    }

    pub async fn excluir_lead(&mut self, id: Id) -> Feito<()> {
        self.trancar_lead(id).await?;
        let quem = self.quem.clone();
        registro::descartar(self.conexao(), &quem, &LEAD, id).await?;
        Ok(())
    }

    pub async fn comentar_lead(&mut self, id: Id, corpo: Option<String>) -> Feito<()> {
        self.trancar_lead(id).await?;
        let Some(corpo) = ate(corpo, 2000, "Comentário")? else { return regra("Escreva o comentário.") };
        let quem = self.quem.clone();
        let campos = vec![("lead_id", id.into()), ("autor_id", quem.id.into()), ("texto", corpo.into())];
        registro::inserir(self.conexao(), &quem, &LEAD_COMENTARIO, campos).await?;
        Ok(())
    }

    pub async fn anexar_ao_lead(&mut self, id: Id, arquivos: &[ArquivoPronto]) -> Feito<()> {
        self.trancar_lead(id).await?;
        let quem = self.quem.clone();
        for a in arquivos {
            let campos = vec![
                ("autor_id", quem.id.into()),
                ("nome_original", a.nome_original.clone().into()),
                ("nome_arquivo", a.nome_arquivo.clone().into()),
                ("mime", a.mime.clone().into()),
                ("caminho", a.caminho.clone().into()),
                ("tamanho", (a.tamanho as i64).into()),
                ("lead_id", id.into()),
            ];
            registro::inserir(self.conexao(), &quem, &LEAD_ANEXO, campos).await?;
        }
        Ok(())
    }

    /// Devolve o arquivo a apagar da pasta depois que a ação valer.
    pub async fn excluir_anexo_do_lead(&mut self, id: Id) -> Feito<Vec<String>> {
        let l = sqlx::query("SELECT lead_id, caminho FROM lead_anexos WHERE id = ? FOR UPDATE")
            .bind(id)
            .fetch_optional(self.conexao())
            .await?
            .ok_or(Erro::NaoAchou("Este anexo não existe mais."))?;
        self.trancar_lead(l.try_get("lead_id")?).await?;
        let quem = self.quem.clone();
        registro::excluir(self.conexao(), &quem, &LEAD_ANEXO, id).await?;
        Ok(vec![l.try_get("caminho")?])
    }
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn centavos_viram_o_texto_da_coluna() {
        assert_eq!(dinheiro(Some(6500)).unwrap(), Valor::Texto("65.00".into()));
        assert_eq!(dinheiro(Some(5)).unwrap(), Valor::Texto("0.05".into()));
        assert_eq!(dinheiro(None).unwrap(), Valor::Nulo);
        assert!(dinheiro(Some(-1)).is_err() && dinheiro(Some(1_000_000_000_000)).is_err());
    }

    #[test]
    fn o_email_precisa_parecer_um() {
        for bom in ["a@b", "maria.silva+x@exemplo.com.br"] {
            assert!(parece_email(bom), "{bom}");
        }
        for ruim in ["", "a", "a@", "@b", "a b@c", "a@b@c", "a@.com", "a@b."] {
            assert!(!parece_email(ruim), "{ruim}");
        }
    }
}
