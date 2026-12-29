//! Quem avisa que o quadro mudou.
//!
//! Há um quadro só na memória, visto por todas as pessoas ligadas. Cada conexão guarda o
//! último que recebeu e calcula a própria diferença; quem ficou para trás pula direto para o
//! mais novo, sem fila de mensagens perdidas.

use std::sync::Arc;
use std::sync::atomic::{AtomicU64, Ordering};
use std::time::Duration;

use chrono::Utc;
use tokio::sync::watch;

use crate::banco::Banco;
use crate::dominio::{Id, Quadro};
use crate::moldura::Sinos;

pub struct Publicador {
    tx: watch::Sender<Arc<Quadro>>,
    sinos: watch::Sender<Arc<Sinos>>,
    /// A marca da Agenda. Só ela viaja: cada tela relê os dias que está mostrando.
    agenda: watch::Sender<String>,
    /// O alerta mais novo do AlfaMonitor. Vazio até a primeira leitura, que não é novidade.
    monitor: watch::Sender<Option<Id>>,
    /// A marca da Manutenção: o vigia trouxe erro, alguém mexeu nas regras ou saiu um changelog.
    manutencao: watch::Sender<Option<String>>,
    /// A marca do Funil de Vendas.
    funil: watch::Sender<Option<String>>,
    /// A marca de Revendas e clientes.
    carteira: watch::Sender<Option<String>>,
    /// A marca de Produtos.
    produtos: watch::Sender<Option<String>>,
    /// A marca do Faturamento.
    faturamento: watch::Sender<Option<String>>,
    /// A marca das Receitas.
    receitas: watch::Sender<Option<String>>,
    /// A marca das Despesas.
    despesas: watch::Sender<Option<String>>,
    /// A marca do Caixa.
    caixa: watch::Sender<Option<String>>,
    /// A marca da Cobrança de revendas.
    boletos: watch::Sender<Option<String>>,
    /// Muda a cada vez que o servidor sobe, para uma versão antiga nunca parecer atual.
    partida: i64,
    contador: AtomicU64,
    /// Ler e publicar em fila: sem isto, uma leitura mais velha poderia sair por último.
    fila: tokio::sync::Mutex<()>,
}

impl Publicador {
    pub fn novo(quadro: Quadro) -> Self {
        let p = Publicador {
            tx: watch::channel(Arc::new(Quadro::default())).0,
            sinos: watch::channel(Arc::default()).0,
            agenda: watch::channel(String::new()).0,
            monitor: watch::channel(None).0,
            manutencao: watch::channel(None).0,
            funil: watch::channel(None).0,
            carteira: watch::channel(None).0,
            produtos: watch::channel(None).0,
            faturamento: watch::channel(None).0,
            receitas: watch::channel(None).0,
            despesas: watch::channel(None).0,
            caixa: watch::channel(None).0,
            boletos: watch::channel(None).0,
            partida: Utc::now().timestamp_millis(),
            contador: AtomicU64::new(0),
            fila: tokio::sync::Mutex::new(()),
        };
        p.publicar(quadro);
        p
    }

    /// Troca o quadro e avisa todo mundo. Igual ao anterior, não faz nada.
    pub fn publicar(&self, mut quadro: Quadro) {
        self.tx.send_if_modified(|atual| {
            if !atual.versao.is_empty() && atual.mesmo_conteudo(&quadro) {
                return false;
            }
            let n = self.contador.fetch_add(1, Ordering::Relaxed);
            quadro.versao = format!("{}-{n}", self.partida);
            *atual = Arc::new(std::mem::take(&mut quadro));
            true
        });
    }

    /// Lê o banco e publica. Quem grava chama isto antes de responder.
    pub async fn atualizar(&self, banco: &Banco) -> sqlx::Result<()> {
        let _vez = self.fila.lock().await;
        self.publicar(banco.quadro().await?);
        Ok(())
    }

    /// O sino de cada pessoa. Sem ninguém olhando, nem pergunta ao banco.
    pub async fn atualizar_sinos(&self, banco: &Banco) -> sqlx::Result<()> {
        if self.sinos.receiver_count() == 0 {
            return Ok(());
        }
        let novos = Arc::new(banco.sinos().await?);
        self.sinos.send_if_modified(|atuais| {
            let mudou = **atuais != *novos;
            *atuais = novos;
            mudou
        });
        Ok(())
    }

    pub fn assinar_sinos(&self) -> watch::Receiver<Arc<Sinos>> {
        self.sinos.subscribe()
    }

    /// Sem ninguém olhando, nem pergunta ao banco.
    pub async fn atualizar_agenda(&self, banco: &Banco) -> sqlx::Result<()> {
        if self.agenda.receiver_count() == 0 {
            return Ok(());
        }
        let nova = banco.marca_da_agenda().await?;
        self.agenda.send_if_modified(|atual| {
            let mudou = *atual != nova;
            *atual = nova;
            mudou
        });
        Ok(())
    }

    pub fn assinar_agenda(&self) -> watch::Receiver<String> {
        self.agenda.subscribe()
    }

    /// Sem ninguém olhando, nem pergunta ao banco.
    pub async fn atualizar_monitor(&self, banco: &Banco) -> sqlx::Result<()> {
        if self.monitor.receiver_count() == 0 {
            return Ok(());
        }
        let novo = banco.ultimo_alerta().await?;
        // A primeira leitura também avisa: um alerta pode ter chegado entre a tela abrir e ela.
        self.monitor.send_if_modified(|atual| atual.replace(novo) != Some(novo));
        Ok(())
    }

    pub fn assinar_monitor(&self) -> watch::Receiver<Option<Id>> {
        self.monitor.subscribe()
    }

    /// Sem ninguém olhando, nem pergunta ao banco.
    pub async fn atualizar_manutencao(&self, banco: &Banco) -> sqlx::Result<()> {
        if self.manutencao.receiver_count() == 0 {
            return Ok(());
        }
        let nova = Some(banco.marca_da_manutencao().await?);
        // Como no Monitor, a primeira leitura também avisa.
        self.manutencao.send_if_modified(|atual| {
            let mudou = *atual != nova;
            atual.clone_from(&nova);
            mudou
        });
        Ok(())
    }

    pub fn assinar_manutencao(&self) -> watch::Receiver<Option<String>> {
        self.manutencao.subscribe()
    }

    /// Sem ninguém olhando, nem pergunta ao banco.
    pub async fn atualizar_funil(&self, banco: &Banco) -> sqlx::Result<()> {
        if self.funil.receiver_count() == 0 {
            return Ok(());
        }
        let nova = Some(banco.marca_do_funil().await?);
        // Como no Monitor, a primeira leitura também avisa.
        self.funil.send_if_modified(|atual| {
            let mudou = *atual != nova;
            atual.clone_from(&nova);
            mudou
        });
        Ok(())
    }

    pub fn assinar_funil(&self) -> watch::Receiver<Option<String>> {
        self.funil.subscribe()
    }

    /// Sem ninguém olhando, nem pergunta ao banco.
    pub async fn atualizar_carteira(&self, banco: &Banco) -> sqlx::Result<()> {
        if self.carteira.receiver_count() == 0 {
            return Ok(());
        }
        let nova = Some(banco.marca_da_carteira().await?);
        // Como no Monitor, a primeira leitura também avisa.
        self.carteira.send_if_modified(|atual| {
            let mudou = *atual != nova;
            atual.clone_from(&nova);
            mudou
        });
        Ok(())
    }

    pub fn assinar_carteira(&self) -> watch::Receiver<Option<String>> {
        self.carteira.subscribe()
    }

    /// Sem ninguém olhando, nem pergunta ao banco.
    pub async fn atualizar_produtos(&self, banco: &Banco) -> sqlx::Result<()> {
        if self.produtos.receiver_count() == 0 {
            return Ok(());
        }
        let nova = Some(banco.marca_dos_produtos().await?);
        // Como no Monitor, a primeira leitura também avisa.
        self.produtos.send_if_modified(|atual| {
            let mudou = *atual != nova;
            atual.clone_from(&nova);
            mudou
        });
        Ok(())
    }

    pub fn assinar_produtos(&self) -> watch::Receiver<Option<String>> {
        self.produtos.subscribe()
    }

    /// Sem ninguém olhando, nem pergunta ao banco.
    pub async fn atualizar_faturamento(&self, banco: &Banco) -> sqlx::Result<()> {
        if self.faturamento.receiver_count() == 0 {
            return Ok(());
        }
        let nova = Some(banco.marca_do_faturamento().await?);
        // Como no Monitor, a primeira leitura também avisa.
        self.faturamento.send_if_modified(|atual| {
            let mudou = *atual != nova;
            atual.clone_from(&nova);
            mudou
        });
        Ok(())
    }

    pub fn assinar_faturamento(&self) -> watch::Receiver<Option<String>> {
        self.faturamento.subscribe()
    }

    /// Sem ninguém olhando, nem pergunta ao banco. Vem depois do Faturamento: usa a marca dele.
    pub async fn atualizar_receitas(&self, banco: &Banco) -> sqlx::Result<()> {
        if self.receitas.receiver_count() == 0 {
            return Ok(());
        }
        let lida = self.faturamento.borrow().clone();
        let Some(faturamento) = lida else { return Ok(()) };
        let nova = Some(banco.marca_das_receitas(&faturamento).await?);
        self.receitas.send_if_modified(|atual| {
            let mudou = *atual != nova;
            atual.clone_from(&nova);
            mudou
        });
        Ok(())
    }

    pub fn assinar_receitas(&self) -> watch::Receiver<Option<String>> {
        self.receitas.subscribe()
    }

    /// Sem ninguém olhando, nem pergunta ao banco.
    pub async fn atualizar_despesas(&self, banco: &Banco) -> sqlx::Result<()> {
        if self.despesas.receiver_count() == 0 {
            return Ok(());
        }
        let nova = Some(banco.marca_das_despesas().await?);
        self.despesas.send_if_modified(|atual| {
            let mudou = *atual != nova;
            atual.clone_from(&nova);
            mudou
        });
        Ok(())
    }

    pub fn assinar_despesas(&self) -> watch::Receiver<Option<String>> {
        self.despesas.subscribe()
    }

    /// Sem ninguém olhando, nem pergunta ao banco.
    pub async fn atualizar_caixa(&self, banco: &Banco) -> sqlx::Result<()> {
        if self.caixa.receiver_count() == 0 {
            return Ok(());
        }
        let nova = Some(banco.marca_do_caixa().await?);
        self.caixa.send_if_modified(|atual| {
            let mudou = *atual != nova;
            atual.clone_from(&nova);
            mudou
        });
        Ok(())
    }

    pub fn assinar_caixa(&self) -> watch::Receiver<Option<String>> {
        self.caixa.subscribe()
    }

    /// Sem ninguém olhando, nem pergunta ao banco. Como as Receitas, usa a marca do Faturamento.
    pub async fn atualizar_boletos(&self, banco: &Banco) -> sqlx::Result<()> {
        if self.boletos.receiver_count() == 0 {
            return Ok(());
        }
        let lida = self.faturamento.borrow().clone();
        let Some(faturamento) = lida else { return Ok(()) };
        let nova = Some(banco.marca_dos_boletos(&faturamento).await?);
        self.boletos.send_if_modified(|atual| {
            let mudou = *atual != nova;
            atual.clone_from(&nova);
            mudou
        });
        Ok(())
    }

    pub fn assinar_boletos(&self) -> watch::Receiver<Option<String>> {
        self.boletos.subscribe()
    }

    pub fn atual(&self) -> Arc<Quadro> {
        self.tx.borrow().clone()
    }

    pub fn assinar(&self) -> watch::Receiver<Arc<Quadro>> {
        self.tx.subscribe()
    }
}

/// Vigia o banco: o resto do AlfaMatriz continua escrevendo nele pelo PHP.
///
/// Uma pergunta leve por segundo, feita uma vez para todas as pessoas ligadas (hoje cada
/// navegador faz a sua). Só quando a resposta muda o quadro é lido de novo.
pub async fn vigiar(banco: Banco, publicador: Arc<Publicador>) {
    let mut ultima = String::new();
    let mut desde_a_leitura = 0u32;
    // As datas do Laravel param no segundo: duas gravações no mesmo segundo deixam a mesma
    // marca. Por isso toda mudança é lida de novo nos dois ciclos seguintes.
    let mut reler = 0u32;

    loop {
        tokio::time::sleep(Duration::from_secs(1)).await;
        desde_a_leitura += 1;

        if let Err(e) = publicador.atualizar_sinos(&banco).await {
            eprintln!("quadro: não leu os avisos ({e})");
        }
        if let Err(e) = publicador.atualizar_agenda(&banco).await {
            eprintln!("quadro: não leu a agenda ({e})");
        }
        if let Err(e) = publicador.atualizar_monitor(&banco).await {
            eprintln!("quadro: não leu os alertas do monitor ({e})");
        }
        if let Err(e) = publicador.atualizar_manutencao(&banco).await {
            eprintln!("quadro: não leu a manutenção ({e})");
        }
        if let Err(e) = publicador.atualizar_funil(&banco).await {
            eprintln!("quadro: não leu o funil ({e})");
        }
        if let Err(e) = publicador.atualizar_carteira(&banco).await {
            eprintln!("quadro: não leu as revendas e os clientes ({e})");
        }
        if let Err(e) = publicador.atualizar_produtos(&banco).await {
            eprintln!("quadro: não leu os produtos ({e})");
        }
        if let Err(e) = publicador.atualizar_faturamento(&banco).await {
            eprintln!("quadro: não leu o faturamento ({e})");
        }
        if let Err(e) = publicador.atualizar_receitas(&banco).await {
            eprintln!("quadro: não leu as receitas ({e})");
        }
        if let Err(e) = publicador.atualizar_despesas(&banco).await {
            eprintln!("quadro: não leu as despesas ({e})");
        }
        if let Err(e) = publicador.atualizar_caixa(&banco).await {
            eprintln!("quadro: não leu o caixa ({e})");
        }
        if let Err(e) = publicador.atualizar_boletos(&banco).await {
            eprintln!("quadro: não leu a cobrança de revendas ({e})");
        }

        let marca = match banco.assinatura().await {
            Ok(m) => m,
            Err(e) => {
                eprintln!("quadro: o banco não respondeu ({e}); tentando de novo");
                tokio::time::sleep(Duration::from_secs(4)).await;
                continue;
            }
        };
        if marca != ultima {
            reler = 3;
        }
        // De minuto em minuto relê de qualquer jeito: pega nome de pessoa e sistema, e
        // a tarefa que passou da idade.
        if reler == 0 && desde_a_leitura < 60 {
            continue;
        }

        match publicador.atualizar(&banco).await {
            Ok(()) => {
                ultima = marca;
                desde_a_leitura = 0;
                reler = reler.saturating_sub(1);
            }
            Err(e) => eprintln!("quadro: falha ao ler as tarefas ({e})"),
        }
    }
}

#[cfg(test)]
mod testes {
    use super::*;
    use crate::dominio::{Etapa, Tarefa};

    fn quadro(titulo: &str) -> Quadro {
        Quadro::montar(vec![Tarefa::nova(1, titulo, Etapa::Aberta, 0)], vec![], vec![], 0, 0)
    }

    #[tokio::test]
    async fn so_avisa_quando_muda_de_verdade() {
        let p = Publicador::novo(quadro("a"));
        let mut rx = p.assinar();
        let v = p.atual().versao.clone();

        p.publicar(quadro("a"));
        assert!(!rx.has_changed().unwrap());
        assert_eq!(p.atual().versao, v);

        p.publicar(quadro("b"));
        assert!(rx.has_changed().unwrap());
        assert_ne!(rx.borrow_and_update().versao, v);
    }

    #[test]
    fn quadro_vazio_tambem_ganha_versao() {
        assert!(!Publicador::novo(Quadro::default()).atual().versao.is_empty());
    }
}
