//! Os arquivos das tarefas, dos leads, das receitas e das despesas, na mesma pasta pública do Laravel. O tipo é decidido pelo
//! conteúdo, nunca pelo nome que a pessoa mandou.

use std::path::{Component, Path, PathBuf};
use std::time::{SystemTime, UNIX_EPOCH};

use image::{DynamicImage, ImageDecoder, ImageReader, Limits, Rgb, RgbImage};

use crate::acoes::{ArquivoPronto, Feito, regra};
use crate::registro::agora;

pub const TETO: usize = 12 * 1024 * 1024;
pub const POR_VEZ: usize = 3;
const LADO: u32 = 320;

/// De quem é o arquivo: cada um tem a sua pasta e a sua frase.
#[derive(Debug, Clone, Copy, PartialEq)]
pub enum Dono {
    Tarefa,
    Lead,
    Receita,
    Despesa,
}

impl Dono {
    fn pasta(self) -> &'static str {
        match self {
            Dono::Tarefa => "imagens/tarefas",
            Dono::Lead => "lead-anexos",
            Dono::Receita => "anexos/cobrancas",
            Dono::Despesa => "anexos/contas-pagar",
        }
    }
    fn recusa(self) -> &'static str {
        match self {
            Dono::Tarefa => "A tarefa aceita imagem, PDF, texto ou log, CSV e planilha do Excel.",
            Dono::Lead => "O lead aceita imagem, PDF, texto, CSV e planilha do Excel.",
            Dono::Receita => "A receita aceita só PDF.",
            Dono::Despesa => "A despesa aceita só PDF.",
        }
    }
}

pub struct Recebido {
    pub nome: String,
    pub bytes: Vec<u8>,
}

/// Extensão e tipo do que veio, se for dos aceitos.
fn reconhecer(nome: &str, b: &[u8]) -> Option<(&'static str, &'static str)> {
    let final_do_nome = nome.rsplit_once('.').map(|(_, e)| e.to_ascii_lowercase()).unwrap_or_default();
    let tem = |agulha: &[u8]| b.windows(agulha.len()).any(|j| j == agulha);
    if b.starts_with(&[0xFF, 0xD8, 0xFF]) {
        return Some(("jpg", "image/jpeg"));
    }
    if b.starts_with(b"\x89PNG\r\n\x1a\n") {
        return Some(("png", "image/png"));
    }
    if b.starts_with(b"GIF87a") || b.starts_with(b"GIF89a") {
        return Some(("gif", "image/gif"));
    }
    if b.starts_with(b"RIFF") && b.get(8..12) == Some(b"WEBP") {
        return Some(("webp", "image/webp"));
    }
    if b.starts_with(b"%PDF-") {
        return Some(("pdf", "application/pdf"));
    }
    if b.starts_with(b"PK\x03\x04") && tem(b"xl/workbook") {
        return Some(("xlsx", "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"));
    }
    if b.starts_with(&[0xD0, 0xCF, 0x11, 0xE0]) && final_do_nome == "xls" {
        return Some(("xls", "application/vnd.ms-excel"));
    }
    // Texto: nada de byte de controle, e nada que um navegador pudesse executar.
    let controle = |&c: &u8| c < 9 || (14..32).contains(&c) && c != 27;
    let corpo = b.strip_prefix(b"\xEF\xBB\xBF").unwrap_or(b);
    let comeco: Vec<u8> = corpo.iter().copied().skip_while(u8::is_ascii_whitespace).take(9).collect();
    let comeco = String::from_utf8_lossy(&comeco).to_ascii_lowercase();
    let codigo = ["<?", "<!", "<html", "<svg", "<script", "<head", "<body", "#!"].iter().any(|i| comeco.starts_with(i));
    if b.is_empty() || b.iter().any(controle) || codigo {
        return None;
    }
    Some(if final_do_nome == "csv" { ("csv", "text/csv") } else { ("txt", "text/plain") })
}

/// Print colado chega sem nome de verdade; o resto perde o que não cabe num nome de arquivo.
/// No lead, na receita e na despesa o nome fica como veio: é uma proposta ou uma nota, e o acento faz falta.
fn nome_de_exibicao(original: &str, extensao: &str, dono: Dono) -> String {
    let base = original.rsplit(['/', '\\']).next().unwrap_or_default();
    let sem_extensao = base.rsplit_once('.').map_or(base, |(n, _)| n);
    if matches!(sem_extensao, "" | "image" | "blob") {
        return format!("captura-{}.{extensao}", agora().format("%Y-%m-%d-%H%M%S"));
    }
    if dono != Dono::Tarefa {
        let nome: Vec<char> = base.chars().filter(|c| !c.is_control()).collect();
        return nome[nome.len().saturating_sub(200)..].iter().collect();
    }
    let limpo: String =
        base.chars().map(|c| if c.is_ascii_alphanumeric() || "._-".contains(c) { c } else { '_' }).collect();
    // Corta o começo, e não a extensão.
    limpo.chars().skip(limpo.len().saturating_sub(200)).collect()
}

/// Uma cópia pequena para a grade, se a imagem for maior que ela.
fn miniatura(bytes: &[u8]) -> Option<Vec<u8>> {
    let mut leitor = ImageReader::new(std::io::Cursor::new(bytes)).with_guessed_format().ok()?;
    let mut limites = Limits::default();
    limites.max_image_width = Some(20_000);
    limites.max_image_height = Some(20_000);
    limites.max_alloc = Some(256 * 1024 * 1024);
    leitor.limits(limites);
    let mut decodificador = leitor.into_decoder().ok()?;
    let (l, a) = decodificador.dimensions();
    if l.max(a) <= LADO {
        return None;
    }
    let giro = decodificador.orientation().ok();
    let mut foto = DynamicImage::from_decoder(decodificador).ok()?;
    if let Some(giro) = giro {
        foto.apply_orientation(giro);
    }
    let pequena = foto.thumbnail(LADO, LADO).to_rgba8();
    // JPEG não tem transparência: o que era transparente vira branco.
    let fundo = RgbImage::from_fn(pequena.width(), pequena.height(), |x, y| {
        let [r, g, b, a] = pequena.get_pixel(x, y).0;
        let mistura = |c: u8| ((u32::from(c) * u32::from(a) + 255 * (255 - u32::from(a))) / 255) as u8;
        Rgb([mistura(r), mistura(g), mistura(b)])
    });
    let mut saida = vec![];
    image::codecs::jpeg::JpegEncoder::new_with_quality(&mut saida, 78).encode_image(&fundo).ok()?;
    Some(saida)
}

/// Confere tudo antes de gravar qualquer um.
pub fn conferir(arquivos: &[Recebido], so_imagem: bool, dono: Dono) -> Feito<()> {
    if arquivos.len() > POR_VEZ {
        return regra(if so_imagem { "Até três imagens por devolução." } else { "Até três arquivos por vez." });
    }
    for a in arquivos {
        if a.bytes.len() > TETO {
            return regra("Cada arquivo precisa ter até 12 MB.");
        }
        match reconhecer(&a.nome, &a.bytes) {
            Some((_, mime)) if matches!(dono, Dono::Receita | Dono::Despesa) && mime != "application/pdf" => return regra(dono.recusa()),
            Some((_, mime)) if !so_imagem || mime.starts_with("image/") => {}
            _ if so_imagem => return regra("A devolução aceita imagem — JPG, PNG, GIF ou WebP."),
            _ => return regra(dono.recusa()),
        }
    }
    Ok(())
}

/// Ou entram todos, ou nenhum: o que já foi escrito sai da pasta se um deles falhar.
pub async fn gravar(pasta: &Path, arquivos: Vec<Recebido>, dono: Dono) -> Feito<Vec<ArquivoPronto>> {
    let mut prontos = vec![];
    match escrever(pasta, arquivos, dono, &mut prontos).await {
        Ok(()) => Ok(prontos),
        Err(e) => {
            apagar_prontos(pasta, &prontos).await;
            Err(e)
        }
    }
}

async fn escrever(pasta: &Path, arquivos: Vec<Recebido>, dono: Dono, prontos: &mut Vec<ArquivoPronto>) -> Feito<()> {
    tokio::fs::create_dir_all(pasta.join(dono.pasta())).await?;
    for (i, a) in arquivos.into_iter().enumerate() {
        let Some((extensao, mime)) = reconhecer(&a.nome, &a.bytes) else {
            return regra(dono.recusa());
        };
        let relogio = SystemTime::now().duration_since(UNIX_EPOCH).unwrap_or_default();
        let base = format!("{:x}{i:x}_{}", relogio.as_nanos(), relogio.as_secs());
        let nome_arquivo = format!("{base}.{extensao}");
        let caminho = format!("{}/{nome_arquivo}", dono.pasta());
        // Entra na lista antes de ir para a pasta: meio arquivo também precisa sair.
        prontos.push(ArquivoPronto {
            nome_original: nome_de_exibicao(&a.nome, extensao, dono),
            nome_arquivo,
            mime: mime.into(),
            caminho: caminho.clone(),
            miniatura: None,
            tamanho: a.bytes.len() as u64,
        });
        tokio::fs::write(pasta.join(&caminho), &a.bytes).await?;
        if dono == Dono::Tarefa && mime.starts_with("image/") {
            let bytes = a.bytes;
            // Reduzir foto grande leva tempo: fora da fila que atende todo mundo.
            let pequena = tokio::task::spawn_blocking(move || miniatura(&bytes)).await.ok().flatten();
            if let Some(p) = pequena {
                let destino = format!("{}/{base}-min.jpg", dono.pasta());
                prontos[i].miniatura = Some(destino.clone());
                tokio::fs::write(pasta.join(&destino), p).await?;
            }
        }
    }
    Ok(())
}

/// O caminho vem do banco, mas nem por isso pode sair da pasta.
pub fn dentro(pasta: &Path, caminho: &str) -> Option<PathBuf> {
    let c = Path::new(caminho);
    (!caminho.is_empty() && c.components().all(|p| matches!(p, Component::Normal(_)))).then(|| pasta.join(c))
}

pub async fn apagar(pasta: &Path, caminhos: &[String]) {
    for c in caminhos {
        if let Some(arquivo) = dentro(pasta, c)
            && let Err(e) = tokio::fs::remove_file(&arquivo).await
            && e.kind() != std::io::ErrorKind::NotFound
        {
            eprintln!("quadro: não apagou {}: {e}", arquivo.display());
        }
    }
}

pub async fn apagar_prontos(pasta: &Path, prontos: &[ArquivoPronto]) {
    let caminhos: Vec<String> =
        prontos.iter().flat_map(|p| [Some(p.caminho.clone()), p.miniatura.clone()]).flatten().collect();
    apagar(pasta, &caminhos).await;
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn o_conteudo_decide_e_nao_o_nome() {
        assert_eq!(reconhecer("foto.txt", &[0xFF, 0xD8, 0xFF, 0]).unwrap().0, "jpg");
        assert_eq!(reconhecer("dados.csv", b"a;b\n1;2").unwrap(), ("csv", "text/csv"));
        assert_eq!(reconhecer("servidor.log", "erro às 10h".as_bytes()).unwrap().0, "txt");
        for (nome, b) in [
            ("a.png", &b"<?php system($_GET[0]);"[..]),
            ("a.txt", b"  <html><script>"),
            ("a.svg", b"<svg onload=alert(1)>"),
            ("a.txt", b"\xEF\xBB\xBF<!DOCTYPE html>"),
            ("a.exe", b"MZ\x90\x00\x03\x00"),
            ("a.zip", b"PK\x03\x04qualquer"),
            ("vazio.txt", b""),
        ] {
            assert!(reconhecer(nome, b).is_none(), "{nome}");
        }
    }

    #[test]
    fn o_nome_nao_leva_caminho_nem_caractere_estranho() {
        assert_eq!(nome_de_exibicao("../../etc/relatório final.pdf", "pdf", Dono::Tarefa), "relat_rio_final.pdf");
        assert_eq!(nome_de_exibicao("C:\\Proposta José.pdf", "pdf", Dono::Lead), "Proposta José.pdf");
        assert!(nome_de_exibicao("image.png", "png", Dono::Lead).starts_with("captura-2"));
        assert!(nome_de_exibicao("", "png", Dono::Tarefa).ends_with(".png"));
    }

    #[test]
    fn nao_sai_da_pasta() {
        let p = Path::new("/dados");
        assert!(dentro(p, "imagens/tarefas/a.png").is_some());
        for ruim in ["../x", "/etc/passwd", "a/../../x", ""] {
            assert!(dentro(p, ruim).is_none(), "{ruim}");
        }
    }

    #[test]
    fn a_miniatura_so_existe_para_imagem_grande() {
        let png = |l, a| {
            let mut b = std::io::Cursor::new(vec![]);
            DynamicImage::new_rgba8(l, a).write_to(&mut b, image::ImageFormat::Png).unwrap();
            b.into_inner()
        };
        assert!(miniatura(&png(320, 200)).is_none());
        let m = image::load_from_memory(&miniatura(&png(1000, 500)).unwrap()).unwrap();
        assert_eq!((m.width(), m.height()), (320, 160));
        assert!(m.to_rgb8().get_pixel(5, 5).0.iter().all(|&c| c > 250), "transparente vira branco");
        assert!(miniatura(b"nada").is_none());
    }
}
