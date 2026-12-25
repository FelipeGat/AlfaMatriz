//! O que o vigia de logs ignora, e quais erros cada regra cala.
//!
//! Espelha `IgnoradosDoVigia` e `VigiaIgnorado`. Quem recebe os erros continua sendo o PHP, com a
//! mesma lista: uma regra tem de calar aqui exatamente o que cala lá. Por isso as expressões
//! regulares, escritas para o PCRE, passam por um tradutor; o `comparativo/regras.php` confere os dois.

use std::sync::LazyLock;

use fancy_regex::Regex;

use crate::dominio::Id;

/// Entre barras é expressão regular. As barras contam: `//` ainda é texto.
pub fn eh_regex(padrao: &str) -> bool {
    padrao.len() > 2 && padrao.starts_with('/') && padrao.ends_with('/')
}

enum Como {
    Texto(String),
    Regex(Box<Regex>),
    /// Expressão que este programa não entende. Não casa com nada, mas também não solta o que já estava calado.
    Estranha,
}

pub struct Regra {
    pub id: Id,
    pub sistema: Option<Id>,
    pub padrao: String,
    como: Como,
}

/// Um erro, do jeito que as regras olham para ele.
pub struct Alvo {
    pub sistema: Id,
    crus: Vec<String>,
    baixos: Vec<String>,
}

/// Letra por letra: o `to_lowercase` do texto inteiro muda o sigma do fim da palavra.
fn baixar(t: &str) -> String {
    t.chars().flat_map(char::to_lowercase).collect()
}

impl Alvo {
    /// O texto cru e o padrão normalizado: quem ignora à mão copia a mensagem como apareceu, e o botão usa o
    /// padrão. E a origem no rastro, para a regra de caminho calar o script avulso que só aparece nele.
    pub fn novo(sistema: Id, padrao: &str, excecao: Option<&str>, mensagem: &str, trecho: Option<&str>) -> Self {
        let texto = match excecao {
            Some(e) if !e.is_empty() && e != "0" => format!("{e}: {mensagem}"),
            _ => mensagem.to_owned(),
        };
        let mut crus = vec![texto.trim_matches([' ', '\t', '\n', '\r', '\0', '\x0b']).to_owned(), padrao.to_owned()];
        crus.extend(trecho.and_then(origem));
        Alvo { sistema, baixos: crus.iter().map(|t| baixar(t)).collect(), crus }
    }
}

impl Regra {
    pub fn nova(id: Id, sistema: Option<Id>, padrao: String) -> Self {
        let como = if eh_regex(&padrao) {
            compilar(&padrao).map_or(Como::Estranha, |r| Como::Regex(Box::new(r)))
        } else {
            Como::Texto(baixar(&padrao))
        };
        Regra { id, sistema, padrao, como }
    }

    fn vale_para(&self, a: &Alvo) -> bool {
        self.sistema.is_none_or(|s| s == a.sistema)
    }

    pub fn cala(&self, a: &Alvo) -> bool {
        self.vale_para(a)
            && match &self.como {
                Como::Texto(t) => a.baixos.iter().any(|x| x.contains(t.as_str())),
                // Expressão que se perde em tentativas não casa, como no PHP.
                Como::Regex(r) => a.crus.iter().any(|x| r.is_match(x).unwrap_or(false)),
                Como::Estranha => false,
            }
    }

    pub fn na_duvida(&self, a: &Alvo) -> bool {
        matches!(self.como, Como::Estranha) && self.vale_para(a)
    }
}

/// A regra do próprio sistema vem antes da global: é ela que a tela oferece desfazer.
pub fn quem_cala<'a>(regras: &'a [Regra], a: &Alvo) -> Option<&'a Regra> {
    let da = |propria: bool| regras.iter().find(|r| r.sistema.is_some() == propria && r.cala(a));
    da(true).or_else(|| da(false))
}

/// O primeiro lugar do rastro que não é de biblioteca: "/caminho/arquivo.php:12".
pub fn origem(trecho: &str) -> Option<String> {
    static QUADRO: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"^#\d+\s+(/[^\s(]+)\((\d+)\)").expect("fixa"));
    static AT: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"\bat\s+(/[^\s:()]+\.php):(\d+)").expect("fixa"));
    trecho.lines().find_map(|linha| {
        let linha = linha.trim();
        let mut achados: Vec<_> = QUADRO.captures_iter(linha).flatten().collect();
        if achados.is_empty() {
            achados = AT.captures_iter(linha).flatten().collect();
        }
        achados.iter().map(|m| format!("{}:{}", &m[1], &m[2])).find(|lugar| !lugar.contains("/vendor/"))
    })
}

/// O padrão de um erro que por acaso é um caminho (`/var/log/`) seria lido como expressão regular:
/// entra escapado, como texto.
pub fn literal(padrao: &str) -> String {
    if !eh_regex(padrao) {
        return padrao.to_owned();
    }
    let mut s = String::from("/");
    for c in padrao.chars() {
        if r".\+*?[^]$(){}=!<>|:-#/".contains(c) {
            s.push('\\');
        }
        s.push(c);
    }
    s + "/"
}

/// Compila um padrão entre barras como o `preg_match($padrao.'iu')`. `None`: inválido.
pub fn compilar(padrao: &str) -> Option<Regex> {
    let miolo = padrao.strip_prefix('/')?.strip_suffix('/')?;
    Regex::new(&format!("(?i){}", traduzir(miolo)?)).ok()
}

/// `{2}`, `{2,}` e `{2,5}`. O resto entre chaves é texto, e os padrões do vigia têm muito `{n}`.
fn repeticao(resto: &str) -> Option<&str> {
    let fim = resto.find('}')?;
    let (de, ate) = resto[..fim].split_once(',').unwrap_or((&resto[..fim], ""));
    let numero = |t: &str| t.bytes().all(|b| b.is_ascii_digit());
    (!de.is_empty() && numero(de) && numero(ate)).then(|| &resto[..=fim])
}

fn escapado(c: char, saida: &mut String) {
    if r"\.+*?()|[]{}^$#&-~".contains(c) {
        saida.push('\\');
    }
    saida.push(c);
}

/// Do dialeto do PCRE para o daqui: o que lá é texto e aqui teria outro sentido, e o que só lá existe.
fn traduzir(miolo: &str) -> Option<String> {
    let mut saida = String::with_capacity(miolo.len() + 8);
    let mut resto = miolo.chars();
    let mut na_classe = false;
    // Dentro de `[…]`: o que acabou de entrar não pode começar um intervalo (`\w-.`).
    let mut depois_de_conjunto = false;
    while let Some(c) = resto.next() {
        let antes_era_conjunto = std::mem::take(&mut depois_de_conjunto);
        match c {
            // A primeira barra solta fecha a expressão: o que sobra depois dela não é opção válida.
            '/' => return None,
            '\\' => {
                let e = resto.next()?;
                let conjunto = |dentro: &str, nega: bool| match (na_classe, nega) {
                    (true, false) => dentro.to_owned(),
                    (_, nega) => format!("[{}{dentro}]", if nega { "^" } else { "" }),
                };
                const DEITADO: &str = r" \t\x{a0}\x{1680}\x{180e}\x{2000}-\x{200a}\x{202f}\x{205f}\x{3000}";
                const EM_PE: &str = r"\n\x{b}\x{c}\r\x{85}\x{2028}\x{2029}";
                depois_de_conjunto = na_classe && "dDwWsShHvV".contains(e);
                match e {
                    'h' | 'H' => saida += &conjunto(DEITADO, e == 'H'),
                    'v' | 'V' => saida += &conjunto(EM_PE, e == 'V'),
                    'b' if na_classe => saida += r"\x{8}",
                    'R' if !na_classe => saida += &format!(r"(?>\r\n|[{EM_PE}])"),
                    'N' if !na_classe => saida += r"[^\n]",
                    'Z' if !na_classe => saida += r"(?=\n?\z)",
                    'a' => saida += r"\x{7}",
                    'e' => saida += r"\x{1b}",
                    'E' => {}
                    'Q' => {
                        let texto = resto.as_str();
                        let (literal, depois) = texto.split_once(r"\E").unwrap_or((texto, ""));
                        literal.chars().for_each(|c| escapado(c, &mut saida));
                        resto = depois.chars();
                    }
                    'd' | 'D' | 'w' | 'W' | 's' | 'S' | 'n' | 'r' | 't' | 'f' => {
                        saida.push('\\');
                        saida.push(e);
                    }
                    // O nome ou o número entre chaves vai junto: `\p{Lu}`, `\x{a0}`.
                    'x' | 'p' | 'P' => {
                        saida.push('\\');
                        saida.push(e);
                        if resto.as_str().starts_with('{') {
                            let fim = resto.as_str().find('}')?;
                            saida += &resto.as_str()[..=fim];
                            resto = resto.as_str()[fim + 1..].chars();
                        }
                    }
                    'c' => {
                        let letra = resto.next().filter(char::is_ascii_graphic)?;
                        saida += &format!(r"\x{{{:x}}}", letra.to_ascii_uppercase() as u8 ^ 0x40);
                    }
                    'A' | 'z' | 'b' | 'B' | 'G' | 'K' | 'k' | '1'..='9' if !na_classe => {
                        saida.push('\\');
                        saida.push(e);
                    }
                    e if !e.is_ascii_alphanumeric() => escapado(e, &mut saida),
                    _ => return None,
                }
            }
            ']' if na_classe => {
                na_classe = false;
                saida.push(']');
            }
            '[' if na_classe => match resto.as_str().find(":]").filter(|_| resto.as_str().starts_with(':')) {
                Some(fim) => {
                    saida.push('[');
                    saida += &resto.as_str()[..fim + 2];
                    resto = resto.as_str()[fim + 2..].chars();
                }
                None => saida += r"\[",
            },
            '-' if na_classe && (antes_era_conjunto || saida.ends_with('-')) => saida += r"\-",
            '&' | '~' if na_classe => escapado(c, &mut saida),
            c if na_classe => saida.push(c),
            '[' => {
                na_classe = true;
                saida.push('[');
                if let Some(depois) = resto.as_str().strip_prefix('^') {
                    saida.push('^');
                    resto = depois.chars();
                }
                // Logo no começo, o `]` é texto.
                if let Some(depois) = resto.as_str().strip_prefix(']') {
                    saida += r"\]";
                    resto = depois.chars();
                }
            }
            '{' => match repeticao(resto.as_str()) {
                Some(r) => {
                    saida.push('{');
                    saida += r;
                    resto = resto.as_str()[r.len()..].chars();
                    // Repetir a repetição (`a{2}{3}`) lá é erro.
                    if resto.as_str().strip_prefix('{').and_then(repeticao).is_some() {
                        return None;
                    }
                }
                None => saida += r"\{",
            },
            '}' => saida += r"\}",
            // Lá o fim aceita uma quebra de linha depois.
            '$' => saida += r"(?=\n?\z)",
            c => saida.push(c),
        }
    }
    (!na_classe).then_some(saida)
}

#[cfg(test)]
mod testes {
    use super::*;

    fn casa(padrao: &str, texto: &str) -> bool {
        Regra::nova(1, None, padrao.into()).cala(&Alvo::novo(7, "outra coisa", None, texto, None))
    }

    #[test]
    fn texto_casa_por_pedaco_sem_ligar_para_maiuscula() {
        assert!(casa("NÃO encontrado", "Pedido 3 não Encontrado hoje"));
        assert!(!casa("nao encontrado", "Pedido 3 não encontrado"), "acento conta");
        assert!(casa("[Google] refresh", "erro: [google] refresh falhou"), "colchete em texto é colchete");
        assert!(!eh_regex("//") && eh_regex("/a/") && !eh_regex("/var/log"));
    }

    #[test]
    fn a_expressao_do_pcre_vale_igual_aqui() {
        for (padrao, texto) in [
            (r"/^PHP Parse error: /", "php parse error: x"),
            (r"/Pedido {n} de {id}/", "pedido {N} de {id}"),
            (r"/a{2,3}b/", "xaab"),
            (r"/(421[- ]4\.4\.5|451[- ]4\.3\.0)/", "código 451-4.3.0"),
            (r"/\/var\/www\/_run\.php/", "/var/www/_run.php"),
            (r"/\<b\>\=\!\:\-\#/", "<B>=!:-#"),
            (r"/fim$/", "o fim\n"),
            (r"/[\w-.]+@x/", "a-b.c@x"),
            (r"/[[a]&&b]/", "[&&b]"),
            (r"/[]x]y/", "]y"),
            (r"/\Qa.b(\E\d/", "A.B(3"),
            (r"/(?<!sem )erro/", "um erro"),
            (r"/(a)\1/", "xaA"),
            (r"/a\hb\Rc/", "a b\r\nc"),
            (r"/^\p{Lu}çã\x{6f}$/", "ação"),
        ] {
            assert!(casa(padrao, texto), "{padrao} devia casar com {texto:?}");
        }
        assert!(!casa(r"/a.b/", "a\nb"));
        assert!(!casa(r"/(?<!sem )erro/", "sem erro"));
    }

    #[test]
    fn a_invalida_nao_entra() {
        for p in ["/(/", "/[a/", "/a/b/", r"/a\/", "/*a/", "/a{2}{3}/", r"/\p{Lu/", r"/\y/", "/(?<n/"] {
            assert!(compilar(p).is_none(), "{p}");
        }
    }

    #[test]
    fn o_padrao_do_erro_que_parece_expressao_entra_como_texto() {
        let p = literal("/var/log/[x].(1)/");
        assert_eq!(p, r"/\/var\/log\/\[x\]\.\(1\)\//");
        assert!(casa(&p, "abrindo /var/log/[x].(1)/ agora") && !casa(&p, "/var/log/x"));
        assert_eq!(literal("Pedido {n}"), "Pedido {n}");
    }

    #[test]
    fn a_origem_pula_as_bibliotecas() {
        let t = "#0 /app/vendor/laravel/x.php(12): a()\n#1 /var/www/_run.php(3): b()\n#2 /app/y.php(1)";
        assert_eq!(origem(t).as_deref(), Some("/var/www/_run.php:3"));
        assert_eq!(origem("erro at /app/vendor/z.php:1 e at /app/w.php:88)").as_deref(), Some("/app/w.php:88"));
        assert_eq!(origem("sem rastro"), None);
        let a = Alvo::novo(7, "x", Some("Error"), "y", Some(t));
        assert!(Regra::nova(1, Some(7), "/var/www/_run.php".into()).cala(&a));
        assert!(!Regra::nova(1, Some(8), "/var/www/_run.php".into()).cala(&a), "é de outro sistema");
    }

    #[test]
    fn a_regra_do_sistema_vem_antes_da_global() {
        let r = [Regra::nova(1, None, "erro".into()), Regra::nova(2, Some(7), "um erro".into())];
        assert_eq!(quem_cala(&r, &Alvo::novo(7, "p", None, "um erro", None)).map(|r| r.id), Some(2));
        assert_eq!(quem_cala(&r, &Alvo::novo(8, "p", None, "um erro", None)).map(|r| r.id), Some(1));
        assert!(quem_cala(&r, &Alvo::novo(8, "p", None, "nada", None)).is_none());
    }
}
