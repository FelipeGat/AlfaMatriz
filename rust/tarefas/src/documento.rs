//! CPF e CNPJ, inclusive o CNPJ com letras (T-999). Espelha `App\Support\Documento`.
//!
//! As doze primeiras posições do CNPJ novo aceitam letra; os dois dígitos verificadores continuam números.
//! Letra só conta como parte do documento quando os dígitos conferem: é o que separa 12ABC34501DE35 de
//! "CPF 123.456.789-09", que também soma catorze posições. O que só tem número não é conferido, como sempre foi.

use crate::acoes::{Feito, regra};

/// Sem ponto, barra, traço nem espaço, e em maiúsculas.
pub fn sem_mascara(t: &str) -> String {
    t.chars().filter(|c| c.is_alphanumeric()).map(|c| c.to_ascii_uppercase()).collect()
}

fn digitos_conferem(doc: &str) -> bool {
    let b = doc.as_bytes();
    let (corpo, topo) = match b.len() {
        11 if b.iter().all(u8::is_ascii_digit) => (9, 11),
        14 if b[..12].iter().all(|c| c.is_ascii_digit() || c.is_ascii_uppercase()) && b[12..].iter().all(u8::is_ascii_digit) => (12, 9),
        _ => return false,
    };
    if b.iter().all(|c| *c == b[0]) {
        return false;
    }
    (corpo..b.len()).all(|n| {
        // Da direita para a esquerda o peso vai de 2 até o topo e recomeça. A letra vale o código ASCII menos 48.
        let soma: u32 = b[..n].iter().rev().zip((2..=topo).cycle()).map(|(c, peso)| u32::from(c - b'0') * peso).sum();
        let resto = soma % 11;
        u32::from(b[n] - b'0') == if resto < 2 { 0 } else { 11 - resto }
    })
}

/// Sem o "CNPJ:" ou "CPF" que alguém escreveu na frente do número.
fn sem_rotulo(junto: &str) -> &str {
    junto.strip_prefix("CNPJ").or_else(|| junto.strip_prefix("CPF")).unwrap_or(junto)
}

/// O CNPJ com letras que há no texto, limpo.
pub fn com_letras(t: &str) -> Option<String> {
    let junto = sem_mascara(t);
    // "CPF 310.200.192-04": separado do número, CPF é rótulo. Alguns CPFs, somados às três letras, também passam na conta.
    let inicio = t.trim_start().as_bytes();
    let rotulado = inicio.len() > 3 && inicio[..3].eq_ignore_ascii_case(b"CPF") && !inicio[3].is_ascii_alphanumeric();
    [(!rotulado).then_some(junto.as_str()), Some(sem_rotulo(&junto))]
        .into_iter()
        .flatten()
        .find(|d| d.bytes().any(|b| b.is_ascii_uppercase()) && d.len() == 14 && digitos_conferem(d))
        .map(str::to_owned)
}

/// Só o documento: o CNPJ com letras inteiro, ou os números. `None` quando mistura os dois sem ser documento
/// nenhum: cortar as letras daria um número que não é de ninguém.
pub fn limpo(t: &str) -> Option<String> {
    if let Some(doc) = com_letras(t) {
        return Some(doc);
    }
    let junto = sem_mascara(t);
    let numeros: String = junto.chars().filter(char::is_ascii_digit).collect();
    let texto_em_volta = || junto.contains(&numeros) && (numeros.len() == 14 || (numeros.len() == 11 && digitos_conferem(&numeros)));
    let so_numeros = sem_rotulo(&junto).bytes().all(|b| b.is_ascii_digit());
    (!numeros.is_empty() && (so_numeros || texto_em_volta())).then_some(numeros)
}

/// O documento digitado num cadastro, já limpo. O que tem letra e não é documento só passa se já estava gravado
/// assim, e fica como está: há ficha antiga com texto no campo, e recusá-la impediria de mudar o resto.
pub fn conferir(digitado: &str, gravado: Option<&str>) -> Feito<String> {
    match limpo(digitado) {
        Some(doc) => Ok(doc),
        None if gravado == Some(digitado) => Ok(digitado.to_owned()),
        None if !digitado.chars().any(char::is_alphabetic) => Ok(sem_mascara(digitado)),
        None => regra("CNPJ inválido. Confira as letras e os números."),
    }
}

#[cfg(test)]
mod testes {
    use super::*;

    #[test]
    fn o_cnpj_com_letras_se_limpa_sem_perder_as_letras() {
        for t in ["12.ABC.345/01DE-35", "12abc34501de35", " 12.abc.345/01de–35 ", "CNPJ: 12.ABC.345/01DE-35", "CNPJ 12ABC34501DE35"] {
            assert_eq!(limpo(t).as_deref(), Some("12ABC34501DE35"), "{t}");
        }
        assert_eq!(limpo("AB.CDE.FGH/0001-95").as_deref(), Some("ABCDEFGH000195"));
    }

    #[test]
    fn so_numero_segue_como_era() {
        assert_eq!(limpo("12.345.678/0001-90").as_deref(), Some("12345678000190"));
        assert_eq!(limpo("123.456.789-00").as_deref(), Some("12345678900"));
        assert_eq!(limpo("CPF 310.200.192-04").as_deref(), Some("31020019204"));
        assert_eq!(limpo("CPF: 123.456.789-00").as_deref(), Some("12345678900"));
        assert_eq!(limpo("12345678000190 matriz").as_deref(), Some("12345678000190"));
        assert_eq!(conferir(&"1".repeat(19), None).ok(), Some("1".repeat(19)));
        assert_eq!(conferir("-", None).ok().as_deref(), Some(""));
    }

    #[test]
    fn letra_que_nao_confere_nao_vira_outro_numero() {
        for t in ["12.ABC.345/01DE-36", "12ABC34501DE3", "12ABC34501DEA5", "12ÁBC34501DE35", "123.456.789-00 x", "isento"] {
            assert_eq!(limpo(t), None, "{t}");
            assert!(conferir(t, None).is_err(), "{t}");
            assert_eq!(conferir(t, Some(t)).ok().as_deref(), Some(t));
        }
    }
}
