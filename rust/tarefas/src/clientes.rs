//! Revendas e clientes: quem vende, quem usa, e a licença de cada um em cada sistema.
//! Espelha `RevendaController`, `ClienteController`, `GerenciadorLicencaService` e os dois provisionadores.

use std::collections::{BTreeMap, HashMap};

use chrono::{Days, Months, NaiveDate};
use serde::{Deserialize, Serialize};
use serde_json::{Map, Value, json};
use sqlx::{MySqlConnection, Row};

use crate::acoes::{Acao, Aviso, Erro, Feito, ate, dia, presente, regra};
use crate::banco::{Banco, texto};
use crate::documento;
use crate::dominio::Id;
use crate::funil::{Opcao, dinheiro, parece_email};
use crate::matriz::{self, Contrato, Sistema};
use crate::registro::{self, CLIENTE, Campos, PESSOA, REVENDA, Valor};
use crate::sessao::{Chaveiro, Quem};

const CLASSE_CLIENTE: &str = "App\\Models\\Cliente";
const CLASSE_REVENDA: &str = "App\\Models\\Revenda";
/// Falta isto para acabar, e a licença já pede atenção.
const DIAS_VENCENDO: u64 = 15;

const SEM_CLIENTE: Erro = Erro::NaoAchou("Este cliente não existe mais.");
const SEM_REVENDA: Erro = Erro::NaoAchou("Esta revenda não existe mais.");

// ---- o que a tela lê ------------------------------------------------------------------------

/// Em que pé está a licença. A ordem é a da gravidade.
#[derive(Debug, Clone, Copy, PartialEq, Eq, PartialOrd, Ord, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Licenca {
    Suspensa,
    Vencida,
    Vencendo,
    Pendente,
    Ativa,
    SemLicenca,
}

impl Licenca {
    /// Três caminhos preenchem o retrato, e cada um grava um campo: basta um para haver licença.
    fn ler(saas: Option<&str>, status: Option<&str>, numero: Option<&str>, fim: Option<NaiveDate>, hoje: NaiveDate) -> Self {
        match saas {
            Some("bloqueado") => return Licenca::Suspensa,
            Some("pendente") => return Licenca::Pendente,
            _ => {}
        }
        if saas.is_none() && status.is_none() && numero.is_none() {
            return Licenca::SemLicenca;
        }
        match fim {
            Some(f) if f < hoje => Licenca::Vencida,
            Some(f) if f <= hoje + Days::new(DIAS_VENCENDO) => Licenca::Vencendo,
            _ => Licenca::Ativa,
        }
    }
}

/// O cliente num sistema.
#[derive(Debug, Clone, Serialize)]
pub struct Uso {
    pub sistema: Id,
    pub ativo: bool,
    pub licenca: Licenca,
    pub plano: Option<String>,
    pub inicio: Option<NaiveDate>,
    pub fim: Option<NaiveDate>,
    /// Em centavos. Sem licença, ou suspensa, não vale nada.
    pub valor: Option<i64>,
    /// Há uma licença do outro lado: só assim dá para renovar ou suspender.
    pub tem_licenca: bool,
    pub desde: Option<NaiveDate>,
    pub saiu: Option<NaiveDate>,
    /// Quantos módulos ativos ele tem neste sistema.
    pub modulos: i64,
    /// O que o sistema mediu: academias, funcionários, unidades.
    pub medido: Option<i64>,
}

#[derive(Debug, Clone, Copy, Default, PartialEq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum Pagamento {
    #[default]
    SemCobranca,
    EmDia,
    Atrasado,
}

#[derive(Debug, Clone, Serialize)]
pub struct Cliente {
    pub id: Id,
    pub nome: String,
    pub razao_social: Option<String>,
    pub fantasia: Option<String>,
    pub documento: Option<String>,
    pub pessoa_fisica: bool,
    pub ativo: bool,
    pub revenda: Option<Id>,
    /// Vem junto porque a revenda pode ter saído da lista. Sem nome, ela foi removida.
    pub revenda_nome: Option<String>,
    pub cidade: Option<String>,
    pub uf: Option<String>,
    /// Paga por contrato mensal; senão, é avulso.
    pub contrato: bool,
    /// Em centavos.
    pub valor: Option<i64>,
    pub vence_dia: Option<i64>,
    pub email: Option<String>,
    pub telefone: Option<String>,
    pub sistemas: Vec<Uso>,
    pub pagamento: Pagamento,
    pub dias_de_atraso: i64,
}

#[derive(Debug, Clone, Default, Serialize)]
pub struct Revenda {
    pub id: Id,
    pub nome: String,
    pub cnpj: Option<String>,
    pub contato: Option<String>,
    pub email: Option<String>,
    pub telefone: Option<String>,
    pub ativo: bool,
    pub desde: Option<NaiveDate>,
    /// Os clientes ativos dela.
    pub clientes: i64,
    pub inativos: i64,
    /// O que ela paga neste mês, e o que pagou no passado, em centavos.
    pub mensal: i64,
    pub mensal_antes: i64,
    /// Os sistemas que os clientes ativos dela usam.
    pub sistemas: Vec<Id>,
    /// Quantas cobranças dela venceram sem pagamento.
    pub em_atraso: i64,
    /// Já existe no sistema onde as revendas têm acesso próprio.
    pub provisionada: bool,
}

/// O que cada produto permite fazer daqui.
#[derive(Debug, Clone, Serialize)]
pub struct Produto {
    pub id: Id,
    pub unidade: Option<String>,
    /// A licença dele se decide aqui.
    pub licencas: bool,
    /// Cadastrar o cliente aqui já o cria lá.
    pub cria_cliente: bool,
    /// Lá o cliente precisa nascer com um administrador.
    pub pede_admin: bool,
}

#[derive(Debug, Serialize)]
pub struct Carteira {
    /// Muda quando qualquer cadastro, licença ou cobrança muda.
    pub marca: String,
    pub revendas: Vec<Revenda>,
    pub clientes: Vec<Cliente>,
    /// As revendas ativas, que se pode escolher.
    pub escolhiveis: Vec<Opcao>,
    pub produtos: Vec<Produto>,
    /// O sistema onde a revenda ganha acesso próprio.
    pub provisionador: Option<Opcao>,
    /// Todos os clientes ativos, e tudo o que se cobra por mês: a parte de cada revenda sai daqui.
    pub base: i64,
    pub mensal: i64,
}

/// O resto do cadastro, que só a ficha aberta mostra.
#[derive(Debug, Default, Serialize)]
pub struct Ficha {
    pub desde: Option<NaiveDate>,
    pub cep: Option<String>,
    pub logradouro: Option<String>,
    pub numero: Option<String>,
    pub complemento: Option<String>,
    pub bairro: Option<String>,
    pub inscricao_estadual: Option<String>,
    pub inscricao_municipal: Option<String>,
    pub nota_fiscal: bool,
    pub boleto: bool,
    pub observacoes: Option<String>,
    pub emails: Vec<Email>,
    pub telefones: Vec<Telefone>,
    pub modulos: Vec<Modulo>,
    /// As cobranças dele: quantas em aberto, e quanto somam em centavos.
    pub cobrancas: i64,
    pub em_aberto: i64,
    pub valor_em_aberto: i64,
}

#[derive(Debug, Clone, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct Email {
    pub email: String,
    pub principal: bool,
    pub financeiro: bool,
}
#[derive(Debug, Clone, Default, Serialize, Deserialize)]
#[serde(default)]
pub struct Telefone {
    pub telefone: String,
    pub principal: bool,
}

/// Quem contrata e cancela módulo é o painel de cada sistema: aqui é só o retrato.
#[derive(Debug, Serialize)]
pub struct Modulo {
    pub nome: String,
    pub sistema: Id,
    pub estado: String,
    pub valor: Option<i64>,
    pub fim: Option<NaiveDate>,
}

impl Banco {
    pub async fn marca_da_carteira(&self) -> sqlx::Result<String> {
        sqlx::query_scalar(
            "SELECT CONCAT_WS('-',
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, nome, cnpj, contato_nome, contato_email,
                   contato_telefone, ativo, data_cadastro))), 0)) FROM revendas WHERE deleted_at IS NULL),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, revenda_id, nome, nome_fantasia, razao_social,
                   cpf_cnpj, tipo_pessoa, cep, logradouro, numero, bairro, cidade, uf, complemento, inscricao_estadual,
                   inscricao_municipal, nota_fiscal, ativo, tipo_cliente, valor_mensal, dia_vencimento,
                   forma_pagamento_recebimento, data_cadastro, observacoes))), 0)) FROM clientes WHERE deleted_at IS NULL),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, licenca_status, plano, licenca_valor,
                   licenca_inicio_em, licenca_fim_em, licenca_id_externo, status_saas, ativo, cancelado_em, uso_unidades))), 0))
                  FROM cliente_sistema),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(cliente_id, email, principal, financeiro))), 0)) FROM cliente_emails),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(cliente_id, telefone, principal))), 0)) FROM cliente_telefones),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, status, valor_mensal, data_fim))), 0)) FROM cliente_modulo),
               (SELECT CONCAT(COUNT(*), '.', COALESCE(SUM(CRC32(JSON_ARRAY(id, revenda_id, cliente_id, valor, data_vencimento, status))), 0))
                  FROM cobrancas),
               (SELECT COUNT(*) FROM origens_externas),
               (SELECT COALESCE(SUM(CRC32(JSON_ARRAY(id, ativo, natureza, CAST(capacidades AS CHAR)))), 0) FROM sistemas))",
        )
        .fetch_one(self.pool())
        .await
    }

    pub async fn carteira(&self, quem: &Quem) -> sqlx::Result<Carteira> {
        // Antes de ler: mudança que chegar no meio deixa a marca velha, e a tela lê de novo.
        let marca = self.marca_da_carteira().await?;
        let hoje = registro::agora().date();
        let clientes = self.clientes(hoje).await?;
        let mut c = self.pool().acquire().await?;
        let provisionador = Sistema::com(&mut c, "provisiona_revenda").await?.into_iter().next();
        let revendas = if quem.revendas.ler {
            self.revendas(&clientes, provisionador.as_ref().map(|s| s.id), hoje).await?
        } else {
            vec![]
        };
        let produtos = sqlx::query(
            "SELECT id, unidade_cobranca, CAST(capacidades AS CHAR) AS capacidades FROM sistemas
              WHERE natureza = 'produto' AND ativo = 1 ORDER BY nome",
        )
        .fetch_all(&mut *c)
        .await?
        .iter()
        .map(|l| {
            let sabe = matriz::capacidades(texto(l, "capacidades")?);
            let sabe = |x: &str| sabe.iter().any(|c| c == x);
            Ok(Produto {
                id: l.try_get("id")?,
                unidade: texto(l, "unidade_cobranca")?,
                licencas: sabe("gerencia_licenca"),
                cria_cliente: sabe("provisiona_cliente"),
                pede_admin: sabe("exige_admin_no_cliente"),
            })
        })
        .collect::<sqlx::Result<_>>()?;
        let escolhiveis = sqlx::query("SELECT id, nome FROM revendas WHERE ativo = 1 AND deleted_at IS NULL ORDER BY nome, id")
            .fetch_all(&mut *c)
            .await?
            .iter()
            .map(|l| Ok(Opcao { id: l.try_get("id")?, nome: l.try_get("nome")? }))
            .collect::<sqlx::Result<_>>()?;
        let mensal = sqlx::query_scalar(
            "SELECT CAST(COALESCE(SUM(valor), 0) * 100 AS SIGNED) FROM cobrancas
              WHERE tipo IN ('locacao_sistema', 'direta') AND status <> 'cancelado' AND competencia = ?",
        )
        .bind(hoje.format("%Y-%m").to_string())
        .fetch_one(&mut *c)
        .await?;
        Ok(Carteira {
            marca,
            base: clientes.iter().filter(|c| c.ativo).count() as i64,
            revendas,
            clientes: if quem.clientes.ler { clientes } else { vec![] },
            escolhiveis,
            produtos,
            provisionador: provisionador.map(|s| Opcao { id: s.id, nome: s.nome }),
            mensal,
        })
    }

    async fn clientes(&self, hoje: NaiveDate) -> sqlx::Result<Vec<Cliente>> {
        let mut usos: HashMap<Id, Vec<Uso>> = HashMap::new();
        for l in sqlx::query(
            "SELECT v.cliente_id, v.sistema_id, v.ativo, v.status_saas, v.licenca_status, v.licenca_id_externo, v.plano,
                    v.licenca_inicio_em, v.licenca_fim_em, CAST(v.licenca_valor * 100 AS SIGNED) AS valor, v.ativado_em,
                    v.cancelado_em, CAST(v.uso_unidades AS SIGNED) AS medido,
                    (SELECT COUNT(*) FROM cliente_modulo m JOIN modulos d ON d.id = m.modulo_id
                      WHERE m.cliente_id = v.cliente_id AND d.sistema_id = v.sistema_id AND m.status = 'ativo') AS modulos
               FROM cliente_sistema v ORDER BY v.id",
        )
        .fetch_all(self.pool())
        .await?
        {
            let numero = texto(&l, "licenca_id_externo")?;
            let fim: Option<NaiveDate> = l.try_get("licenca_fim_em")?;
            let licenca = Licenca::ler(
                texto(&l, "status_saas")?.as_deref(),
                texto(&l, "licenca_status")?.as_deref(),
                numero.as_deref(),
                fim,
                hoje,
            );
            usos.entry(l.try_get("cliente_id")?).or_default().push(Uso {
                sistema: l.try_get("sistema_id")?,
                ativo: l.try_get("ativo")?,
                licenca,
                plano: texto(&l, "plano")?,
                inicio: l.try_get("licenca_inicio_em")?,
                fim,
                valor: if matches!(licenca, Licenca::SemLicenca | Licenca::Suspensa) { None } else { l.try_get("valor")? },
                tem_licenca: numero.is_some(),
                desde: l.try_get("ativado_em")?,
                saiu: l.try_get("cancelado_em")?,
                modulos: l.try_get("modulos")?,
                medido: l.try_get("medido")?,
            });
        }
        sqlx::query(
            "SELECT c.id, c.nome, c.razao_social, c.nome_fantasia, c.cpf_cnpj, c.tipo_pessoa, c.ativo, c.revenda_id,
                    r.nome AS revenda_nome, c.cidade, c.uf, c.tipo_cliente, CAST(c.valor_mensal * 100 AS SIGNED) AS valor,
                    CAST(c.dia_vencimento AS SIGNED) AS dia,
                    (SELECT e.email FROM cliente_emails e WHERE e.cliente_id = c.id ORDER BY e.principal DESC, e.id LIMIT 1) AS email,
                    (SELECT t.telefone FROM cliente_telefones t WHERE t.cliente_id = c.id ORDER BY t.principal DESC, t.id LIMIT 1) AS telefone,
                    (SELECT COUNT(*) FROM cobrancas b WHERE b.cliente_id = c.id) AS cobrancas,
                    (SELECT MIN(b.data_vencimento) FROM cobrancas b
                      WHERE b.cliente_id = c.id AND b.status = 'pendente' AND b.data_vencimento < ?) AS vencida
               FROM clientes c LEFT JOIN revendas r ON r.id = c.revenda_id AND r.deleted_at IS NULL
              WHERE c.deleted_at IS NULL ORDER BY c.nome, c.id",
        )
        .bind(hoje)
        .fetch_all(self.pool())
        .await?
        .iter()
        .map(|l| {
            let id = l.try_get("id")?;
            let vencida: Option<NaiveDate> = l.try_get("vencida")?;
            let mut sistemas = usos.remove(&id).unwrap_or_default();
            sistemas.sort_by_key(|u| u.licenca);
            Ok(Cliente {
                id,
                nome: l.try_get("nome")?,
                razao_social: texto(l, "razao_social")?,
                fantasia: texto(l, "nome_fantasia")?,
                documento: texto(l, "cpf_cnpj")?,
                pessoa_fisica: l.try_get::<String, _>("tipo_pessoa")? == "PF",
                ativo: l.try_get("ativo")?,
                revenda: l.try_get("revenda_id")?,
                revenda_nome: texto(l, "revenda_nome")?,
                cidade: texto(l, "cidade")?,
                uf: texto(l, "uf")?,
                contrato: l.try_get::<String, _>("tipo_cliente")? == "CONTRATO",
                valor: l.try_get("valor")?,
                vence_dia: l.try_get("dia")?,
                email: texto(l, "email")?,
                telefone: texto(l, "telefone")?,
                sistemas,
                pagamento: if vencida.is_some() {
                    Pagamento::Atrasado
                } else if l.try_get::<i64, _>("cobrancas")? > 0 {
                    Pagamento::EmDia
                } else {
                    Pagamento::SemCobranca
                },
                dias_de_atraso: vencida.map_or(0, |v| (hoje - v).num_days()),
            })
        })
        .collect()
    }

    async fn revendas(&self, clientes: &[Cliente], onde: Option<Id>, hoje: NaiveDate) -> sqlx::Result<Vec<Revenda>> {
        let mes = hoje.format("%Y-%m").to_string();
        let anterior = (hoje - Months::new(1)).format("%Y-%m").to_string();
        let mut revendas = sqlx::query(
            "SELECT r.id, r.nome, r.cnpj, r.contato_nome, r.contato_email, r.contato_telefone, r.ativo, r.data_cadastro,
                    (SELECT CAST(COALESCE(SUM(b.valor), 0) * 100 AS SIGNED) FROM cobrancas b WHERE b.revenda_id = r.id
                        AND b.tipo IN ('locacao_sistema', 'direta') AND b.status <> 'cancelado' AND b.competencia = ?) AS mensal,
                    (SELECT CAST(COALESCE(SUM(b.valor), 0) * 100 AS SIGNED) FROM cobrancas b WHERE b.revenda_id = r.id
                        AND b.tipo IN ('locacao_sistema', 'direta') AND b.status <> 'cancelado' AND b.competencia = ?) AS mensal_antes,
                    (SELECT COUNT(*) FROM cobrancas b
                      WHERE b.revenda_id = r.id AND b.status = 'pendente' AND b.data_vencimento < ?) AS em_atraso,
                    EXISTS (SELECT 1 FROM origens_externas o
                             WHERE o.entidade_type = ? AND o.entidade_id = r.id AND o.sistema_id = ?) AS provisionada
               FROM revendas r WHERE r.deleted_at IS NULL ORDER BY r.nome, r.id",
        )
        .bind(mes)
        .bind(anterior)
        .bind(hoje)
        .bind(CLASSE_REVENDA)
        .bind(onde)
        .fetch_all(self.pool())
        .await?
        .iter()
        .map(|l| {
            Ok(Revenda {
                id: l.try_get("id")?,
                nome: l.try_get("nome")?,
                cnpj: texto(l, "cnpj")?,
                contato: texto(l, "contato_nome")?,
                email: texto(l, "contato_email")?,
                telefone: texto(l, "contato_telefone")?,
                ativo: l.try_get("ativo")?,
                desde: l.try_get("data_cadastro")?,
                mensal: l.try_get("mensal")?,
                mensal_antes: l.try_get("mensal_antes")?,
                em_atraso: l.try_get("em_atraso")?,
                provisionada: l.try_get::<i64, _>("provisionada")? != 0,
                ..Revenda::default()
            })
        })
        .collect::<sqlx::Result<Vec<_>>>()?;
        contar_clientes(&mut revendas, clientes);
        Ok(revendas)
    }

    pub async fn ficha_do_cliente(&self, id: Id) -> Feito<Ficha> {
        let l = sqlx::query(
            "SELECT data_cadastro, cep, logradouro, numero, complemento, bairro, inscricao_estadual, inscricao_municipal,
                    nota_fiscal, forma_pagamento_recebimento, observacoes,
                    (SELECT COUNT(*) FROM cobrancas b WHERE b.cliente_id = clientes.id) AS cobrancas,
                    (SELECT COUNT(*) FROM cobrancas b WHERE b.cliente_id = clientes.id AND b.status = 'pendente') AS em_aberto,
                    (SELECT CAST(COALESCE(SUM(b.valor), 0) * 100 AS SIGNED) FROM cobrancas b
                      WHERE b.cliente_id = clientes.id AND b.status = 'pendente') AS valor_em_aberto
               FROM clientes WHERE id = ? AND deleted_at IS NULL",
        )
        .bind(id)
        .fetch_optional(self.pool())
        .await?
        .ok_or(SEM_CLIENTE)?;
        let modulos = sqlx::query(
            "SELECT d.nome, d.sistema_id, m.status, CAST(m.valor_mensal * 100 AS SIGNED) AS valor, m.data_fim
               FROM cliente_modulo m JOIN modulos d ON d.id = m.modulo_id JOIN sistemas s ON s.id = d.sistema_id
              WHERE m.cliente_id = ? ORDER BY s.nome, d.codigo",
        )
        .bind(id)
        .fetch_all(self.pool())
        .await?
        .iter()
        .map(|m| {
            Ok(Modulo {
                nome: m.try_get("nome")?,
                sistema: m.try_get("sistema_id")?,
                estado: m.try_get("status")?,
                valor: m.try_get("valor")?,
                fim: m.try_get("data_fim")?,
            })
        })
        .collect::<sqlx::Result<_>>()?;
        let emails = sqlx::query("SELECT email, principal, financeiro FROM cliente_emails WHERE cliente_id = ? ORDER BY principal DESC, id")
            .bind(id)
            .fetch_all(self.pool())
            .await?
            .iter()
            .map(|e| Ok(Email { email: e.try_get("email")?, principal: e.try_get("principal")?, financeiro: e.try_get("financeiro")? }))
            .collect::<sqlx::Result<_>>()?;
        let telefones = sqlx::query("SELECT telefone, principal FROM cliente_telefones WHERE cliente_id = ? ORDER BY principal DESC, id")
            .bind(id)
            .fetch_all(self.pool())
            .await?
            .iter()
            .map(|t| Ok(Telefone { telefone: t.try_get("telefone")?, principal: t.try_get("principal")? }))
            .collect::<sqlx::Result<_>>()?;
        Ok(Ficha {
            desde: l.try_get("data_cadastro")?,
            cep: texto(&l, "cep")?,
            logradouro: texto(&l, "logradouro")?,
            numero: texto(&l, "numero")?,
            complemento: texto(&l, "complemento")?,
            bairro: texto(&l, "bairro")?,
            inscricao_estadual: texto(&l, "inscricao_estadual")?,
            inscricao_municipal: texto(&l, "inscricao_municipal")?,
            nota_fiscal: l.try_get("nota_fiscal")?,
            boleto: l.try_get::<String, _>("forma_pagamento_recebimento")? == "boleto",
            observacoes: texto(&l, "observacoes")?,
            emails,
            telefones,
            modulos,
            cobrancas: l.try_get("cobrancas")?,
            em_aberto: l.try_get("em_aberto")?,
            valor_em_aberto: l.try_get("valor_em_aberto")?,
        })
    }
}

/// Quantos clientes cada revenda tem, e o que eles usam.
pub fn contar_clientes(revendas: &mut [Revenda], clientes: &[Cliente]) {
    for r in revendas {
        let mut sistemas = std::collections::BTreeSet::new();
        for c in clientes.iter().filter(|c| c.revenda == Some(r.id)) {
            if !c.ativo {
                r.inativos += 1;
                continue;
            }
            r.clientes += 1;
            sistemas.extend(c.sistemas.iter().filter(|u| u.ativo).map(|u| u.sistema));
        }
        r.sistemas = sistemas.into_iter().collect();
    }
}

// ---- o que a tela manda ---------------------------------------------------------------------

/// Quem vai administrar o cadastro do outro lado. A senha só passa por aqui: não fica no banco nem na auditoria.
#[derive(Default, Deserialize)]
#[serde(default)]
pub struct Administrador {
    nome: String,
    email: String,
    senha: String,
}

impl Administrador {
    fn conferir(self) -> Feito<Self> {
        let nome = self.nome.trim().to_owned();
        let email = self.email.trim().to_owned();
        if nome.is_empty() {
            return regra("Diga o nome de quem vai administrar.");
        }
        if nome.chars().count() > 100 {
            return regra("Nome de quem vai administrar: até 100 caracteres.");
        }
        if !parece_email(&email) || email.chars().count() > 255 {
            return regra("O e-mail de quem vai administrar não parece válido.");
        }
        if self.senha.chars().count() < 8 {
            return regra("A senha de quem vai administrar precisa de 8 caracteres ou mais.");
        }
        Ok(Administrador { nome, email, senha: self.senha })
    }
}

/// Na criação, o que faltar fica no padrão; na edição, o que faltar não muda.
#[derive(Default, Deserialize)]
#[serde(default)]
pub struct Dados {
    revenda: Option<Id>,
    pessoa_fisica: Option<bool>,
    #[serde(deserialize_with = "presente")]
    nome: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    razao_social: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    fantasia: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    documento: Option<Option<String>>,
    contrato: Option<bool>,
    /// Em centavos.
    #[serde(deserialize_with = "presente")]
    valor: Option<Option<i64>>,
    #[serde(deserialize_with = "presente")]
    vence_dia: Option<Option<i64>>,
    boleto: Option<bool>,
    nota_fiscal: Option<bool>,
    ativo: Option<bool>,
    #[serde(deserialize_with = "presente")]
    desde: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    cep: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    logradouro: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    numero: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    complemento: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    bairro: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    cidade: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    uf: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    inscricao_estadual: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    inscricao_municipal: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    observacoes: Option<Option<String>>,
    emails: Option<Vec<Email>>,
    telefones: Option<Vec<Telefone>>,
    /// Só na criação: depois, cada sistema entra e sai sozinho.
    sistemas: Vec<Id>,
    admins: BTreeMap<Id, Administrador>,
}

#[derive(Default, Deserialize)]
#[serde(default)]
pub struct DadosDaRevenda {
    #[serde(deserialize_with = "presente")]
    nome: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    cnpj: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    contato: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    email: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    telefone: Option<Option<String>>,
    #[serde(deserialize_with = "presente")]
    desde: Option<Option<String>>,
    ativo: Option<bool>,
}
impl DadosDaRevenda {
    pub(crate) fn so_o_cnpj(cnpj: Option<Option<String>>) -> Self {
        Self { cnpj, ..Self::default() }
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Gesto {
    Liberar,
    Renovar,
    Bloquear,
    Desbloquear,
}

impl Gesto {
    fn chave(self) -> &'static str {
        match self {
            Gesto::Liberar => "liberar",
            Gesto::Renovar => "renovar",
            Gesto::Bloquear => "bloquear",
            Gesto::Desbloquear => "desbloquear",
        }
    }

    /// Dar licença é uma permissão; tirar e devolver o acesso é outra.
    pub fn pode(self, q: &Quem) -> bool {
        match self {
            Gesto::Liberar | Gesto::Renovar => q.clientes.liberar,
            Gesto::Bloquear | Gesto::Desbloquear => q.clientes.suspender,
        }
    }
}

#[derive(Deserialize)]
pub struct Operacao {
    pub gesto: Gesto,
    #[serde(default)]
    anual: bool,
    /// Em centavos.
    valor: Option<i64>,
    obs: Option<String>,
    /// Até quando ia a licença que a tela mostrava: se alguém renovou antes, a segunda não passa por cima.
    #[serde(default, deserialize_with = "presente")]
    fim: Option<Option<NaiveDate>>,
}

pub(crate) fn formal(texto: Option<String>, limite: usize, nome: &str) -> Feito<Option<String>> {
    let v = ate(texto, limite, nome)?;
    if v.as_deref().is_some_and(|e| !parece_email(e)) {
        return regra("Este e-mail não parece válido.");
    }
    Ok(v)
}

/// Como o cadastro está, para a edição que muda só um pedaço.
struct Atual {
    nome: String,
    revenda: Option<Id>,
    pessoa_fisica: bool,
    razao_social: Option<String>,
    fantasia: Option<String>,
    contrato: bool,
    valor: Option<i64>,
    vence_dia: Option<i64>,
}

/// Os nomes andam juntos: o que aparece nas listas sai do tipo de pessoa e dos outros dois.
fn nomes(d: &mut Dados, atual: Option<&Atual>) -> Feito<Campos> {
    if atual.is_some()
        && d.pessoa_fisica.is_none()
        && d.nome.is_none()
        && d.razao_social.is_none()
        && d.fantasia.is_none()
    {
        return Ok(vec![]);
    }
    let fisica = d.pessoa_fisica.unwrap_or(atual.is_some_and(|a| a.pessoa_fisica));
    let mandou = |v: &mut Option<Option<String>>, tinha: Option<String>| v.take().unwrap_or(tinha);
    if fisica {
        let nome = mandou(&mut d.nome, atual.map(|a| a.nome.clone()));
        let Some(nome) = ate(nome, 255, "Nome")? else { return regra("Diga o nome do cliente.") };
        return Ok(vec![
            ("tipo_pessoa", "PF".into()),
            ("nome", nome.clone().into()),
            ("razao_social", nome.into()),
            ("nome_fantasia", Valor::Nulo),
        ]);
    }
    let razao = mandou(&mut d.razao_social, atual.map(|a| a.razao_social.clone().unwrap_or_else(|| a.nome.clone())));
    let fantasia = mandou(&mut d.fantasia, atual.and_then(|a| a.fantasia.clone()));
    let Some(razao) = ate(razao, 255, "Razão social")? else { return regra("Diga a razão social do cliente.") };
    let fantasia = ate(fantasia, 255, "Nome fantasia")?;
    Ok(vec![
        ("tipo_pessoa", "PJ".into()),
        ("nome", fantasia.clone().unwrap_or_else(|| razao.clone()).into()),
        ("razao_social", razao.into()),
        ("nome_fantasia", fantasia.into()),
    ])
}

fn contrato(d: &Dados, atual: Option<&Atual>) -> Feito<Campos> {
    if atual.is_some() && d.contrato.is_none() && d.valor.is_none() && d.vence_dia.is_none() {
        return Ok(vec![]);
    }
    let mensal = d.contrato.unwrap_or(atual.is_some_and(|a| a.contrato));
    if !mensal {
        return Ok(vec![("tipo_cliente", "AVULSO".into()), ("valor_mensal", Valor::Nulo), ("dia_vencimento", Valor::Nulo)]);
    }
    let Some(valor) = d.valor.unwrap_or(atual.and_then(|a| a.valor)) else {
        return regra("Diga o valor mensal do contrato.");
    };
    if valor > 9_999_999_999 {
        return regra("O valor é grande demais.");
    }
    let Some(dia) = d.vence_dia.unwrap_or(atual.and_then(|a| a.vence_dia)) else {
        return regra("Diga o dia do vencimento.");
    };
    if !(1..=28).contains(&dia) {
        return regra("O dia do vencimento vai de 1 a 28.");
    }
    Ok(vec![("tipo_cliente", "CONTRATO".into()), ("valor_mensal", dinheiro(Some(valor))?), ("dia_vencimento", dia.into())])
}

impl Acao {
    /// O documento que a ficha tem hoje.
    async fn gravado(&mut self, sql: &'static str, id: Option<Id>) -> Feito<Option<String>> {
        let Some(id) = id else { return Ok(None) };
        Ok(sqlx::query_scalar::<_, Option<String>>(sql).bind(id).fetch_optional(self.conexao()).await?.flatten())
    }

    // ---- revendas -------------------------------------------------------------------------

    pub(crate) async fn colunas_da_revenda(&mut self, d: DadosDaRevenda, id: Option<Id>) -> Feito<Campos> {
        let mut campos: Campos = vec![];
        if let Some(nome) = d.nome {
            let Some(nome) = ate(nome, 255, "Nome")? else { return regra("Diga o nome da revenda.") };
            campos.push(("nome", nome.into()));
        }
        if let Some(v) = d.cnpj {
            let mut v = ate(v, 18, "CNPJ")?;
            if let Some(cnpj) = &mut v {
                // Só com números, fica como foi escrito; com letras, vai limpo, que é como os outros sistemas o recebem.
                if cnpj.chars().any(char::is_alphabetic) {
                    let gravado = self.gravado("SELECT cnpj FROM revendas WHERE id = ?", id).await?;
                    if gravado.as_ref() != Some(cnpj) || documento::com_letras(cnpj).is_some() {
                        *cnpj = documento::conferir(cnpj, None)?;
                    }
                }
                // A revenda removida também conta: o banco não aceita dois CNPJs iguais.
                let dona: Option<(String, i64)> = sqlx::query_as(
                    "SELECT nome, deleted_at IS NOT NULL FROM revendas
                      WHERE (cnpj = ? OR UPPER(REGEXP_REPLACE(cnpj, '[^0-9A-Za-z]', '')) = ?) AND id <> ? LIMIT 1",
                )
                .bind(&*cnpj)
                .bind(documento::sem_mascara(cnpj))
                .bind(id.unwrap_or(0))
                .fetch_optional(self.conexao())
                .await?;
                match dona {
                    Some((nome, 0)) => return regra(format!("Este CNPJ já é da revenda {nome}.")),
                    Some((nome, _)) => return regra(format!("Este CNPJ é da revenda {nome}, que foi removida.")),
                    None => {}
                }
            }
            campos.push(("cnpj", v.into()));
        }
        if let Some(v) = d.contato {
            campos.push(("contato_nome", ate(v, 255, "Contato")?.into()));
        }
        if let Some(v) = d.email {
            campos.push(("contato_email", formal(v, 255, "E-mail")?.into()));
        }
        if let Some(v) = d.telefone {
            campos.push(("contato_telefone", ate(v, 30, "Telefone")?.into()));
        }
        if let Some(v) = d.desde {
            campos.push(("data_cadastro", dia(v, "Desde quando é revenda")?.into()));
        }
        if let Some(v) = d.ativo {
            campos.push(("ativo", v.into()));
        }
        Ok(campos)
    }

    pub async fn criar_revenda(&mut self, mut d: DadosDaRevenda) -> Feito<Id> {
        d.nome = d.nome.or(Some(None));
        d.ativo = d.ativo.or(Some(true));
        let campos = self.colunas_da_revenda(d, None).await?;
        let quem = self.quem.clone();
        Ok(registro::inserir(self.conexao(), &quem, &REVENDA, campos).await?)
    }

    pub(crate) async fn trancar_revenda(&mut self, id: Id) -> Feito<sqlx::mysql::MySqlRow> {
        sqlx::query(
            "SELECT nome, cnpj, contato_nome, contato_email, contato_telefone FROM revendas
              WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
        )
        .bind(id)
        .fetch_optional(self.conexao())
        .await?
        .ok_or(SEM_REVENDA)
    }

    pub async fn mudar_revenda(&mut self, id: Id, d: DadosDaRevenda) -> Feito<()> {
        self.trancar_revenda(id).await?;
        let campos = self.colunas_da_revenda(d, Some(id)).await?;
        let quem = self.quem.clone();
        registro::alterar(self.conexao(), &quem, &REVENDA, id, campos).await?;
        Ok(())
    }

    pub async fn excluir_revenda(&mut self, id: Id) -> Feito<()> {
        self.trancar_revenda(id).await?;
        let quem = self.quem.clone();
        registro::descartar(self.conexao(), &quem, &REVENDA, id).await?;
        Ok(())
    }

    /// Cria a revenda do outro lado e dá a ela o acesso ao painel daqui. Devolve a frase para a tela.
    pub async fn provisionar_revenda(&mut self, id: Id, admin: Administrador, contrato: &Contrato, chaveiro: &Chaveiro) -> Feito<String> {
        let r = self.trancar_revenda(id).await?;
        let nome: String = r.try_get("nome")?;
        let quem = self.quem.clone();
        let c = self.conexao();
        let Some(sistema) = Sistema::com(c, "provisiona_revenda").await?.into_iter().next() else {
            return regra("Nenhum sistema da matriz provisiona revenda.");
        };
        let admin = admin.conferir()?;
        if matriz::ancora(c, CLASSE_REVENDA, id, sistema.id).await?.is_some() {
            return regra(format!("A revenda {nome} já está provisionada no {}.", sistema.nome));
        }
        // Antes de criar qualquer coisa lá: dar a conta de outra pessoa à revenda trancaria essa pessoa fora.
        let conta: Option<(Id, Option<Id>, i64)> =
            sqlx::query_as("SELECT id, revenda_id, deleted_at IS NOT NULL FROM users WHERE email = ? FOR UPDATE")
                .bind(&admin.email)
                .fetch_optional(&mut *c)
                .await?;
        match conta {
            Some((_, _, 1)) => return regra("Este e-mail é de uma conta excluída. Use outro."),
            Some((_, dona, _)) if dona != Some(id) => {
                return regra(if dona.is_some() {
                    "Este e-mail já é de outra revenda. Use outro."
                } else {
                    "Este e-mail já é de uma conta da Alfa, que perderia o acesso. Use outro."
                });
            }
            _ => {}
        }
        // Embaralhar a senha leva um quarto de segundo de processador: fora da fila dos outros pedidos.
        let senha = admin.senha.clone();
        let embaralhada = tokio::task::spawn_blocking(move || {
            bcrypt::hash_with_result(senha, 12).map(|h| h.format_for_version(bcrypt::Version::TwoY))
        })
        .await
        .ok()
        .and_then(Result::ok);
        let Some(embaralhada) = embaralhada else { return regra("Esta senha não serve. Use outra, com até 72 caracteres.") };

        let campo = |nome: &str| texto(&r, nome);
        let corpo = json!({
            "nome_revenda": nome,
            // A revenda gravada antes de se limpar o CNPJ com letras ainda o tem com pontos.
            "cnpj": campo("cnpj")?.map(|c| documento::com_letras(&c).unwrap_or(c)),
            "email": campo("contato_email")?,
            "telefone": campo("contato_telefone")?,
            "contato_adm": campo("contato_nome")?,
            "email_adm": campo("contato_email")?,
            "nome_admin": admin.nome,
            "email_admin": admin.email,
            "senha_admin": admin.senha,
        });
        let dados = contrato.enviar(chaveiro, &sistema, "/revendas", &corpo).await?;
        ancorar(c, CLASSE_REVENDA, id, &sistema, &dados).await?;

        let conta = match conta {
            Some((conta, ..)) => conta,
            None => {
                let campos: Campos = vec![
                    ("name", admin.nome.into()),
                    ("email", admin.email.clone().into()),
                    ("password", Valor::Segredo(embaralhada)),
                    ("revenda_id", id.into()),
                    ("ativo", true.into()),
                    ("primeiro_acesso", false.into()),
                ];
                registro::inserir(c, &quem, &PESSOA, campos).await?
            }
        };
        sqlx::query("INSERT IGNORE INTO perfil_user (user_id, perfil_id) SELECT ?, id FROM perfis WHERE slug = 'revenda'")
            .bind(conta)
            .execute(&mut *c)
            .await?;
        let mudou = Map::from_iter([("administrador".to_owned(), json!({"de": null, "para": admin.email}))]);
        registro::anotar(c, &quem, &REVENDA, id, "provisionou", &format!("{nome} · {}", sistema.nome), Some(mudou)).await?;
        Ok(format!("Revenda {nome} provisionada no {} e com acesso ao painel.", sistema.nome))
    }

    // ---- clientes -------------------------------------------------------------------------

    async fn colunas_do_cliente(&mut self, mut d: Dados, atual: Option<(Id, &Atual)>) -> Feito<Campos> {
        let como_esta = atual.map(|a| a.1);
        let mut campos = nomes(&mut d, como_esta)?;
        campos.extend(contrato(&d, como_esta)?);
        match d.revenda {
            Some(r) if como_esta.is_none_or(|a| a.revenda != Some(r)) => {
                let escolhivel: i64 = sqlx::query_scalar("SELECT COUNT(*) FROM revendas WHERE id = ? AND deleted_at IS NULL")
                    .bind(r)
                    .fetch_one(self.conexao())
                    .await?;
                if escolhivel == 0 {
                    return regra("Esta revenda não existe mais.");
                }
                campos.push(("revenda_id", r.into()));
            }
            None if como_esta.is_none() => return regra("Escolha a revenda do cliente."),
            _ => {}
        }
        if let Some(v) = d.documento {
            let v = match ate(v, 20, "CPF ou CNPJ")? {
                Some(v) => {
                    let gravado = self.gravado("SELECT cpf_cnpj FROM clientes WHERE id = ?", atual.map(|a| a.0)).await?;
                    Some(documento::conferir(&v, gravado.as_deref())?).filter(|v| !v.is_empty())
                }
                None => None,
            };
            if let Some(numero) = &v {
                if numero.len() > 18 {
                    return regra("CPF ou CNPJ: até 18 caracteres.");
                }
                let dono: Option<String> = sqlx::query_scalar(
                    "SELECT nome FROM clientes WHERE deleted_at IS NULL AND id <> ?
                        AND UPPER(REGEXP_REPLACE(cpf_cnpj, '[^0-9A-Za-z]', '')) = ? LIMIT 1",
                )
                .bind(atual.map_or(0, |a| a.0))
                .bind(numero)
                .fetch_optional(self.conexao())
                .await?;
                if let Some(dono) = dono {
                    return regra(format!("Este documento já é do cliente {dono}."));
                }
            }
            campos.push(("cpf_cnpj", v.into()));
        }
        if let Some(v) = d.boleto {
            campos.push(("forma_pagamento_recebimento", if v { "boleto" } else { "faturado" }.into()));
        }
        if let Some(v) = d.desde {
            campos.push(("data_cadastro", dia(v, "Data de cadastro")?.into()));
        }
        for (coluna, valor, limite, nome) in [
            ("cep", d.cep, 10, "CEP"),
            ("logradouro", d.logradouro, 255, "Logradouro"),
            ("numero", d.numero, 20, "Número"),
            ("bairro", d.bairro, 100, "Bairro"),
            ("cidade", d.cidade, 100, "Cidade"),
            ("uf", d.uf.map(|v| v.map(|v| v.to_uppercase())), 2, "UF"),
            ("complemento", d.complemento, 100, "Complemento"),
            ("inscricao_estadual", d.inscricao_estadual, 30, "Inscrição estadual"),
            ("inscricao_municipal", d.inscricao_municipal, 30, "Inscrição municipal"),
            ("observacoes", d.observacoes, 10_000, "Observações"),
        ] {
            if let Some(v) = valor {
                campos.push((coluna, ate(v, limite, nome)?.into()));
            }
        }
        if let Some(v) = d.ativo {
            campos.push(("ativo", v.into()));
        }
        if let Some(v) = d.nota_fiscal {
            campos.push(("nota_fiscal", v.into()));
        }
        Ok(campos)
    }

    /// O cliente nasce aqui e, no sistema que pede, nasce lá também. Se lá recusar, não nasce em lugar nenhum.
    pub async fn criar_cliente(&mut self, mut d: Dados, contrato: &Contrato, chaveiro: &Chaveiro) -> Feito<Id> {
        let emails = d.emails.take().unwrap_or_default();
        let telefones = d.telefones.take().unwrap_or_default();
        let mut admins = std::mem::take(&mut d.admins);
        let mut sistemas = std::mem::take(&mut d.sistemas);
        sistemas.sort_unstable();
        sistemas.dedup();
        d.ativo = d.ativo.or(Some(true));
        d.nota_fiscal = d.nota_fiscal.or(Some(false));
        let campos = self.colunas_do_cliente(d, None).await?;
        let quem = self.quem.clone();
        let hoje = self.agora.date();
        let id = registro::inserir(self.conexao(), &quem, &CLIENTE, campos).await?;

        let antes = self.sistemas_ativos(id).await?;
        for &s in &sistemas {
            self.existe("sistemas", Some(s), "Este sistema não existe mais.").await?;
            sqlx::query("INSERT INTO cliente_sistema (cliente_id, sistema_id, ativo, ativado_em) VALUES (?, ?, 1, ?)")
                .bind(id)
                .bind(s)
                .bind(hoje)
                .execute(self.conexao())
                .await?;
        }
        self.anotar_sistemas(id, antes).await?;
        self.regravar_emails(id, emails).await?;
        self.regravar_telefones(id, telefones).await?;

        for sistema in Sistema::com(self.conexao(), "provisiona_cliente").await? {
            if !sistemas.contains(&sistema.id) {
                continue;
            }
            let admin = if sistema.suporta("exige_admin_no_cliente") {
                admins.remove(&sistema.id).unwrap_or_default().conferir()?
            } else {
                Administrador::default()
            };
            self.provisionar_cliente(id, &sistema, admin, contrato, chaveiro).await?;
        }
        Ok(id)
    }

    async fn provisionar_cliente(&mut self, id: Id, s: &Sistema, admin: Administrador, contrato: &Contrato, chaveiro: &Chaveiro) -> Feito<()> {
        let agora = self.agora;
        let hoje = agora.date();
        let c = self.conexao();
        let l = sqlx::query(
            "SELECT c.nome, c.cpf_cnpj, c.cidade, c.uf, c.revenda_id, r.nome AS revenda,
                    (SELECT t.telefone FROM cliente_telefones t WHERE t.cliente_id = c.id ORDER BY t.principal DESC, t.id LIMIT 1) AS telefone
               FROM clientes c LEFT JOIN revendas r ON r.id = c.revenda_id AND r.deleted_at IS NULL WHERE c.id = ?",
        )
        .bind(id)
        .fetch_one(&mut *c)
        .await?;
        let nome: String = l.try_get("nome")?;
        let la = match l.try_get::<Option<Id>, _>("revenda_id")? {
            Some(r) => matriz::ancora(c, CLASSE_REVENDA, r, s.id).await?,
            None => None,
        };
        let Some(la) = la else {
            return regra(format!(
                "A revenda deste cliente ainda não está provisionada no {}. Provisione a revenda antes de cadastrar clientes para ela.",
                s.nome
            ));
        };
        let corpo = json!({
            "revenda_id_externo": la,
            "nome": nome,
            "cnpj": texto(&l, "cpf_cnpj")?,
            "telefone": texto(&l, "telefone")?,
            "cidade": texto(&l, "cidade")?,
            "uf": texto(&l, "uf")?,
            "nome_admin": admin.nome,
            "email_admin": admin.email,
            "senha_admin": admin.senha,
        });
        let dados = contrato.enviar(chaveiro, s, "/clientes", &corpo).await?;
        ancorar(c, CLASSE_CLIENTE, id, s, &dados).await?;
        let status = dados["status"].as_str().unwrap_or("pendente");
        sqlx::query(
            "UPDATE cliente_sistema SET ativo = 1, ativado_em = ?, status_saas = ?, bloqueia_acesso = 0, updated_at = ?
              WHERE cliente_id = ? AND sistema_id = ?",
        )
        .bind(hoje)
        .bind(status)
        .bind(agora)
        .bind(id)
        .bind(s.id)
        .execute(&mut *c)
        .await?;
        if status != "pendente" {
            return Ok(());
        }
        let meta = match texto(&l, "revenda")? {
            Some(r) => format!("{} · pedido de {r}", s.nome),
            None => s.nome.clone(),
        };
        let aviso = Aviso::dos_clientes("licenca_pendente", "atencao", "clock", format!("{nome} aguarda liberação de licença"), meta);
        let decidem: Vec<Id> = sqlx::query_scalar(
            "SELECT DISTINCT u.id FROM users u
               JOIN perfil_user pu ON pu.user_id = u.id
               JOIN perfil_permissao pp ON pp.perfil_id = pu.perfil_id AND pp.incluir = 1
               JOIN permissoes p ON p.id = pp.permissao_id AND p.recurso = 'licencas'
              WHERE u.ativo = 1 AND u.deleted_at IS NULL AND u.revenda_id IS NULL ORDER BY u.id",
        )
        .fetch_all(&mut *c)
        .await?;
        for para in decidem {
            self.avisar(Some(para), &aviso).await?;
        }
        Ok(())
    }

    async fn trancar_cliente(&mut self, id: Id) -> Feito<Atual> {
        let l = sqlx::query(
            "SELECT nome, revenda_id, tipo_pessoa, razao_social, nome_fantasia, tipo_cliente,
                    CAST(valor_mensal * 100 AS SIGNED) AS valor, CAST(dia_vencimento AS SIGNED) AS dia
               FROM clientes WHERE id = ? AND deleted_at IS NULL FOR UPDATE",
        )
        .bind(id)
        .fetch_optional(self.conexao())
        .await?
        .ok_or(SEM_CLIENTE)?;
        Ok(Atual {
            nome: l.try_get("nome")?,
            revenda: l.try_get("revenda_id")?,
            pessoa_fisica: l.try_get::<String, _>("tipo_pessoa")? == "PF",
            razao_social: texto(&l, "razao_social")?,
            fantasia: texto(&l, "nome_fantasia")?,
            contrato: l.try_get::<String, _>("tipo_cliente")? == "CONTRATO",
            valor: l.try_get("valor")?,
            vence_dia: l.try_get("dia")?,
        })
    }

    pub async fn mudar_cliente(&mut self, id: Id, mut d: Dados) -> Feito<()> {
        let atual = self.trancar_cliente(id).await?;
        let (emails, telefones) = (d.emails.take(), d.telefones.take());
        let campos = self.colunas_do_cliente(d, Some((id, &atual))).await?;
        let quem = self.quem.clone();
        registro::alterar(self.conexao(), &quem, &CLIENTE, id, campos).await?;
        if let Some(lista) = emails {
            self.regravar_emails(id, lista).await?;
        }
        if let Some(lista) = telefones {
            self.regravar_telefones(id, lista).await?;
        }
        Ok(())
    }

    pub async fn excluir_cliente(&mut self, id: Id) -> Feito<()> {
        self.trancar_cliente(id).await?;
        let quem = self.quem.clone();
        registro::descartar(self.conexao(), &quem, &CLIENTE, id).await?;
        Ok(())
    }

    /// Registra que o cliente usa ou deixou de usar um sistema. Do outro lado nada muda.
    pub async fn trocar_sistema(&mut self, id: Id, sistema: Id, usa: bool) -> Feito<()> {
        self.trancar_cliente(id).await?;
        let antes = self.sistemas_ativos(id).await?;
        let agora = self.agora;
        let hoje = agora.date();
        let vinculo: Option<(bool, Option<String>)> =
            sqlx::query_as("SELECT ativo, status_saas FROM cliente_sistema WHERE cliente_id = ? AND sistema_id = ? FOR UPDATE")
                .bind(id)
                .bind(sistema)
                .fetch_optional(self.conexao())
                .await?;
        let q = match (vinculo, usa) {
            (Some((true, _)), true) | (Some((false, _)) | None, false) => return Ok(()),
            // Quem ativa o que está pendente é a liberação da licença.
            (Some((false, Some(s))), true) if s == "pendente" => {
                return regra("Este pedido ainda espera a liberação da licença. É ela que ativa o sistema.");
            }
            (Some(_), true) => sqlx::query("UPDATE cliente_sistema SET ativo = 1, cancelado_em = NULL, updated_at = ? WHERE cliente_id = ? AND sistema_id = ?")
                .bind(agora)
                .bind(id)
                .bind(sistema),
            (Some(_), false) => sqlx::query("UPDATE cliente_sistema SET ativo = 0, cancelado_em = ?, updated_at = ? WHERE cliente_id = ? AND sistema_id = ?")
                .bind(hoje)
                .bind(agora)
                .bind(id)
                .bind(sistema),
            (None, true) => {
                self.existe("sistemas", Some(sistema), "Este sistema não existe mais.").await?;
                sqlx::query("INSERT INTO cliente_sistema (cliente_id, sistema_id, ativo, ativado_em) VALUES (?, ?, 1, ?)")
                    .bind(id)
                    .bind(sistema)
                    .bind(hoje)
            }
        };
        q.execute(self.conexao()).await?;
        self.anotar_sistemas(id, antes).await
    }

    async fn sistemas_ativos(&mut self, id: Id) -> sqlx::Result<Vec<String>> {
        let mut nomes: Vec<String> = sqlx::query_scalar(
            "SELECT s.nome FROM cliente_sistema v JOIN sistemas s ON s.id = v.sistema_id WHERE v.cliente_id = ? AND v.ativo = 1",
        )
        .bind(id)
        .fetch_all(self.conexao())
        .await?;
        nomes.sort();
        Ok(nomes)
    }

    async fn anotar_sistemas(&mut self, id: Id, antes: Vec<String>) -> Feito<()> {
        let depois = self.sistemas_ativos(id).await?;
        self.anotar_lista(id, "sistemas", &antes, &depois).await
    }

    /// Lista de contatos e de sistemas mora fora da linha do cliente: a auditoria dela é escrita à parte.
    async fn anotar_lista(&mut self, id: Id, campo: &str, antes: &[String], depois: &[String]) -> Feito<()> {
        if antes == depois {
            return Ok(());
        }
        let falado = |l: &[String]| if l.is_empty() { "nenhum".to_owned() } else { l.join(", ") };
        let mudou = Map::from_iter([(campo.to_owned(), json!({"de": falado(antes), "para": falado(depois)}))]);
        let quem = self.quem.clone();
        let c = self.conexao();
        let nome: String = sqlx::query_scalar("SELECT nome FROM clientes WHERE id = ?").bind(id).fetch_one(&mut *c).await?;
        registro::anotar(c, &quem, &CLIENTE, id, "alterou", &nome, Some(mudou)).await?;
        Ok(())
    }

    /// A lista inteira de novo. Só um é o principal: sem escolha, o primeiro.
    async fn regravar_emails(&mut self, id: Id, lista: Vec<Email>) -> Feito<()> {
        const LISTA: &str = "SELECT email FROM cliente_emails WHERE cliente_id = ? ORDER BY email";
        let mut novos = vec![];
        for e in lista {
            if let Some(email) = formal(Some(e.email), 255, "E-mail")? {
                novos.push(Email { email, ..e });
            }
        }
        let principal = novos.iter().position(|e| e.principal).unwrap_or(0);
        let antes: Vec<String> = sqlx::query_scalar(LISTA).bind(id).fetch_all(self.conexao()).await?;
        sqlx::query("DELETE FROM cliente_emails WHERE cliente_id = ?").bind(id).execute(self.conexao()).await?;
        for (i, e) in novos.into_iter().enumerate() {
            let campos = vec![
                ("cliente_id", id.into()),
                ("email", e.email.into()),
                ("principal", (i == principal).into()),
                ("financeiro", e.financeiro.into()),
            ];
            registro::inserir_sem_auditoria(self.conexao(), "cliente_emails", campos).await?;
        }
        let depois: Vec<String> = sqlx::query_scalar(LISTA).bind(id).fetch_all(self.conexao()).await?;
        self.anotar_lista(id, "e-mails", &antes, &depois).await
    }

    async fn regravar_telefones(&mut self, id: Id, lista: Vec<Telefone>) -> Feito<()> {
        const LISTA: &str = "SELECT telefone FROM cliente_telefones WHERE cliente_id = ? ORDER BY telefone";
        let mut novos = vec![];
        for t in lista {
            if let Some(telefone) = ate(Some(t.telefone), 30, "Telefone")? {
                novos.push(Telefone { telefone, ..t });
            }
        }
        let principal = novos.iter().position(|t| t.principal).unwrap_or(0);
        let antes: Vec<String> = sqlx::query_scalar(LISTA).bind(id).fetch_all(self.conexao()).await?;
        sqlx::query("DELETE FROM cliente_telefones WHERE cliente_id = ?").bind(id).execute(self.conexao()).await?;
        for (i, t) in novos.into_iter().enumerate() {
            let campos = vec![("cliente_id", id.into()), ("telefone", t.telefone.into()), ("principal", (i == principal).into())];
            registro::inserir_sem_auditoria(self.conexao(), "cliente_telefones", campos).await?;
        }
        let depois: Vec<String> = sqlx::query_scalar(LISTA).bind(id).fetch_all(self.conexao()).await?;
        self.anotar_lista(id, "telefones", &antes, &depois).await
    }

    // ---- licenças -------------------------------------------------------------------------

    /// Libera, renova, suspende ou reativa no outro sistema, e guarda aqui o que ele respondeu.
    /// O vínculo fica trancado do começo ao fim: dois cliques entram em fila, e o segundo vê o que o primeiro fez.
    pub async fn operar_licenca(&mut self, id: Id, sistema: Id, op: Operacao, contrato: &Contrato, chaveiro: &Chaveiro) -> Feito<String> {
        let agora = self.agora;
        let hoje = agora.date();
        let quem = self.quem.clone();
        let c = self.conexao();
        let cliente = sqlx::query("SELECT nome, revenda_id FROM clientes WHERE id = ? AND deleted_at IS NULL")
            .bind(id)
            .fetch_optional(&mut *c)
            .await?
            .ok_or(SEM_CLIENTE)?;
        let nome: String = cliente.try_get("nome")?;
        let s = Sistema::achar(c, sistema).await?;
        if !s.suporta("gerencia_licenca") {
            return regra(format!("A licença do {} não é gerenciada pela Matriz.", s.nome));
        }
        let Some(v) = sqlx::query(
            "SELECT status_saas, licenca_id_externo, licenca_fim_em FROM cliente_sistema WHERE cliente_id = ? AND sistema_id = ? FOR UPDATE",
        )
        .bind(id)
        .bind(sistema)
        .fetch_optional(&mut *c)
        .await?
        else {
            return regra(format!("Esse cliente não usa o {}.", s.nome));
        };
        if op.gesto == Gesto::Liberar && texto(&v, "status_saas")?.as_deref() != Some("pendente") {
            return regra("A licença desse cliente não está pendente.");
        }
        if op.fim.is_some_and(|f| Some(f) != v.try_get("licenca_fim_em").ok()) {
            return regra("Alguém já mexeu nesta licença. Confira como ela ficou antes de continuar.");
        }
        if op.valor.is_some_and(|v| v < 0) {
            return regra("O valor não pode ser negativo.");
        }
        let obs = ate(op.obs, 500, "Observação")?;
        let numero = texto(&v, "licenca_id_externo")?;
        let termos = json!({
            "tipo": if op.anual { "anual" } else { "mensal" },
            "valor": op.valor.map(|v| v as f64 / 100.0),
            "obs": obs,
        });
        let (caminho, corpo) = match (op.gesto, numero) {
            (Gesto::Liberar, _) => {
                let Some(la) = matriz::ancora(c, CLASSE_CLIENTE, id, sistema).await? else {
                    return regra(format!("Cliente não está ancorado no {}; não há licença para liberar.", s.nome));
                };
                let mut corpo = termos;
                corpo["cliente_id_externo"] = la.into();
                ("/licencas".to_owned(), corpo)
            }
            (g, None) => return regra(format!("Cliente não possui licença no {} para {}.", s.nome, g.chave())),
            (Gesto::Renovar, Some(n)) => (format!("/licencas/{}/renovar", no_caminho(&n)), termos),
            (g, Some(n)) => (format!("/licencas/{}/{}", no_caminho(&n), g.chave()), json!({})),
        };

        let antes = retrato(c, id, sistema).await?;
        let dados = contrato.enviar(chaveiro, &s, &caminho, &corpo).await?;
        let data = |campo: &str| dados[campo].as_str().and_then(|t| t.get(..10)).and_then(|t| t.parse::<NaiveDate>().ok());
        let (inicio, fim) = (data("inicio_em"), data("fim_em"));
        let status = dados["status"].as_str();
        let bloqueia = i64::from(status == Some("bloqueado"));
        // A que só começa depois espera a vez da atual, que é a que continua valendo aqui.
        let na_fila = op.gesto == Gesto::Renovar && inicio.is_some_and(|i| i > hoje);
        if matches!(op.gesto, Gesto::Bloquear | Gesto::Desbloquear) {
            sqlx::query("UPDATE cliente_sistema SET status_saas = ?, bloqueia_acesso = ?, updated_at = ? WHERE cliente_id = ? AND sistema_id = ?")
                .bind(status)
                .bind(bloqueia)
                .bind(agora)
                .bind(id)
                .bind(sistema)
                .execute(&mut *c)
                .await?;
        } else if !na_fila {
            sqlx::query(
                "UPDATE cliente_sistema SET licenca_status = ?, plano = ?, licenca_inicio_em = ?, licenca_fim_em = ?,
                        licenca_id_externo = ?, status_saas = ?, bloqueia_acesso = ?, updated_at = ?
                  WHERE cliente_id = ? AND sistema_id = ?",
            )
            .bind(status)
            .bind(dados["plano"].as_str())
            .bind(inicio)
            .bind(fim)
            .bind(matriz::numero_de_la(&s, &dados).ok())
            .bind(status)
            .bind(bloqueia)
            .bind(agora)
            .bind(id)
            .bind(sistema)
            .execute(&mut *c)
            .await?;
        }
        // A sincronização tira do "usa" quem espera e quem está suspenso. Com a licença valendo de novo ele volta
        // já, senão sumiria da ficha até a próxima hora.
        if bloqueia == 0 && !na_fila {
            sqlx::query("UPDATE cliente_sistema SET ativo = 1, cancelado_em = NULL WHERE cliente_id = ? AND sistema_id = ?")
                .bind(id)
                .bind(sistema)
                .execute(&mut *c)
                .await?;
        }

        let depois = retrato(c, id, sistema).await?;
        let mut mudou = Map::from_iter([("operação".to_owned(), json!({"de": null, "para": op.gesto.chave()}))]);
        for (campo, valor) in depois {
            let era = antes.get(&campo).cloned().unwrap_or(Value::Null);
            if era != valor {
                mudou.insert(campo, json!({"de": era, "para": valor}));
            }
        }
        registro::anotar(c, &quem, &CLIENTE, id, "licenca", &format!("{nome} · {}", s.nome), Some(mudou)).await?;
        self.avisar_a_revenda(cliente.try_get("revenda_id")?, op.gesto, &nome, &s.nome).await?;
        Ok(match op.gesto {
            Gesto::Renovar if na_fila => {
                let falada = |d: Option<NaiveDate>| d.map_or("?".into(), |d| d.format("%d/%m/%Y").to_string());
                format!("Renovação agendada: começa quando a licença em vigor terminar ({} a {}).", falada(inicio), falada(fim))
            }
            Gesto::Renovar => "Licença renovada com sucesso.".into(),
            Gesto::Liberar => "Licença liberada com sucesso.".into(),
            Gesto::Bloquear => "Acesso bloqueado.".into(),
            Gesto::Desbloquear => "Acesso desbloqueado.".into(),
        })
    }

    async fn avisar_a_revenda(&mut self, revenda: Option<Id>, gesto: Gesto, cliente: &str, sistema: &str) -> sqlx::Result<()> {
        let Some(revenda) = revenda else { return Ok(()) };
        let (nivel, icone, titulo) = match gesto {
            Gesto::Liberar => ("marca", "check-circle", format!("Licença de {cliente} liberada")),
            Gesto::Renovar => ("marca", "repeat", format!("Licença de {cliente} renovada")),
            Gesto::Bloquear => ("atencao", "cadeado-fechado", format!("Acesso de {cliente} bloqueado")),
            Gesto::Desbloquear => ("marca", "cadeado-aberto", format!("Acesso de {cliente} desbloqueado")),
        };
        let aviso = Aviso::dos_clientes("licenca", nivel, icone, titulo, sistema.to_owned());
        let dela: Vec<Id> =
            sqlx::query_scalar("SELECT id FROM users WHERE ativo = 1 AND deleted_at IS NULL AND revenda_id = ? ORDER BY id")
                .bind(revenda)
                .fetch_all(self.conexao())
                .await?;
        for para in dela {
            self.avisar(Some(para), &aviso).await?;
        }
        Ok(())
    }
}

/// O número vem do outro sistema: no endereço, só o que cabe num endereço.
fn no_caminho(numero: &str) -> String {
    numero
        .bytes()
        .map(|b| if b.is_ascii_alphanumeric() || b"-_.~".contains(&b) { (b as char).to_string() } else { format!("%{b:02X}") })
        .collect()
}

async fn ancorar(c: &mut MySqlConnection, classe: &'static str, id: Id, s: &Sistema, dados: &Value) -> Feito<()> {
    let campos = vec![
        ("entidade_type", classe.into()),
        ("entidade_id", id.into()),
        ("sistema_id", s.id.into()),
        ("id_externo", matriz::numero_de_la(s, dados)?.into()),
    ];
    registro::inserir_sem_auditoria(c, "origens_externas", campos).await?;
    Ok(())
}

/// Como a licença está gravada aqui: é o que a auditoria compara.
async fn retrato(c: &mut MySqlConnection, cliente: Id, sistema: Id) -> sqlx::Result<Map<String, Value>> {
    let l = sqlx::query(
        "SELECT licenca_status, plano, CAST(licenca_inicio_em AS CHAR) AS licenca_inicio_em,
                CAST(licenca_fim_em AS CHAR) AS licenca_fim_em, status_saas, CAST(bloqueia_acesso AS SIGNED) AS bloqueia_acesso
           FROM cliente_sistema WHERE cliente_id = ? AND sistema_id = ?",
    )
    .bind(cliente)
    .bind(sistema)
    .fetch_one(c)
    .await?;
    let mut m = Map::new();
    for campo in ["licenca_status", "plano", "licenca_inicio_em", "licenca_fim_em", "status_saas"] {
        m.insert(campo.into(), json!(l.try_get::<Option<String>, _>(campo)?));
    }
    m.insert("bloqueia_acesso".into(), json!(l.try_get::<Option<i64>, _>("bloqueia_acesso")?));
    Ok(m)
}

#[cfg(test)]
mod testes {
    use super::*;

    fn em(d: &str) -> NaiveDate {
        d.parse().unwrap()
    }

    #[test]
    fn a_licenca_se_le_dos_campos_que_houver() {
        let hoje = em("2026-12-25");
        let l = |saas, status, numero, fim: Option<&str>| Licenca::ler(saas, status, numero, fim.map(em), hoje);
        assert_eq!(l(None, None, None, None), Licenca::SemLicenca);
        assert_eq!(l(None, None, None, Some("2020-01-01")), Licenca::SemLicenca);
        assert_eq!(l(Some("bloqueado"), Some("ativa"), Some("7"), Some("2020-01-01")), Licenca::Suspensa);
        assert_eq!(l(Some("pendente"), None, None, None), Licenca::Pendente);
        for (fim, espera) in [
            (None, Licenca::Ativa),
            (Some("2026-12-24"), Licenca::Vencida),
            (Some("2026-12-25"), Licenca::Vencendo),
            (Some("2027-01-09"), Licenca::Vencendo),
            (Some("2027-01-10"), Licenca::Ativa),
        ] {
            for so_um in [(Some("ativo"), None, None), (None, Some("ativa"), None), (None, None, Some("7"))] {
                assert_eq!(l(so_um.0, so_um.1, so_um.2, fim), espera, "{fim:?}");
            }
        }
        assert!(Licenca::Suspensa < Licenca::Vencida && Licenca::Pendente < Licenca::Ativa && Licenca::Ativa < Licenca::SemLicenca);
    }

    #[test]
    fn o_numero_da_licenca_nao_sai_do_lugar_no_endereco() {
        assert_eq!(no_caminho("a1b2-c3"), "a1b2-c3");
        assert_eq!(no_caminho("../x?y"), "..%2Fx%3Fy");
    }

    fn atual(pessoa_fisica: bool) -> Atual {
        Atual {
            nome: "Fantasia".into(),
            revenda: Some(1),
            pessoa_fisica,
            razao_social: Some("Razão".into()),
            fantasia: Some("Fantasia".into()),
            contrato: true,
            valor: Some(10_000),
            vence_dia: Some(5),
        }
    }
    fn valor(c: &Campos, nome: &str) -> Valor {
        c.iter().find(|x| x.0 == nome).unwrap_or_else(|| panic!("sem {nome}")).1.clone()
    }

    #[test]
    fn o_nome_das_listas_sai_dos_outros_dois() {
        assert!(nomes(&mut Dados::default(), Some(&atual(false))).unwrap().is_empty());
        let c = nomes(&mut Dados { fantasia: Some(None), ..Dados::default() }, Some(&atual(false))).unwrap();
        assert_eq!(valor(&c, "nome"), "Razão".into());
        let c = nomes(&mut Dados { pessoa_fisica: Some(true), ..Dados::default() }, Some(&atual(false))).unwrap();
        assert_eq!((valor(&c, "razao_social"), valor(&c, "nome_fantasia")), ("Fantasia".into(), Valor::Nulo));
        assert!(nomes(&mut Dados::default(), None).is_err());
        assert!(nomes(&mut Dados { razao_social: Some(Some("  ".into())), ..Dados::default() }, None).is_err());
    }

    #[test]
    fn contrato_pede_valor_e_dia_e_o_avulso_nao_guarda_nenhum() {
        assert!(contrato(&Dados { contrato: Some(true), ..Dados::default() }, None).is_err());
        assert!(contrato(&Dados { vence_dia: Some(Some(29)), ..Dados::default() }, Some(&atual(false))).is_err());
        let c = contrato(&Dados { valor: Some(Some(5)), ..Dados::default() }, Some(&atual(false))).unwrap();
        assert_eq!((valor(&c, "valor_mensal"), valor(&c, "dia_vencimento")), (Valor::Texto("0.05".into()), Valor::Int(5)));
        let c = contrato(&Dados { contrato: Some(false), valor: Some(Some(5)), ..Dados::default() }, Some(&atual(false))).unwrap();
        assert_eq!((valor(&c, "valor_mensal"), valor(&c, "dia_vencimento")), (Valor::Nulo, Valor::Nulo));
    }
}
