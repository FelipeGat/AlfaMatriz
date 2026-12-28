//! Em quem confiar ao falar com os outros sistemas em https.
//!
//! Vale a lista pública de sempre. Um sistema de teste que só existe na rede interna não tem
//! certificado público: o dele fica numa pasta, em `<endereço>.crt`, e só é aceito naquele endereço
//! e se for exatamente o mesmo. Sem a pasta, como na produção, nada muda.

use std::collections::HashMap;
use std::path::Path;
use std::sync::Arc;

use rustls::client::WebPkiServerVerifier;
use rustls::client::danger::{HandshakeSignatureValid, ServerCertVerified, ServerCertVerifier};
use rustls::crypto::CryptoProvider;
use rustls::pki_types::pem::PemObject;
use rustls::pki_types::{CertificateDer, ServerName, UnixTime};
use rustls::{ClientConfig, DigitallySignedStruct, RootCertStore, SignatureScheme};

#[derive(Debug)]
struct Confere {
    publicos: Arc<WebPkiServerVerifier>,
    da_casa: HashMap<String, CertificateDer<'static>>,
}

impl ServerCertVerifier for Confere {
    fn verify_server_cert(
        &self,
        dele: &CertificateDer<'_>,
        meio: &[CertificateDer<'_>],
        nome: &ServerName<'_>,
        ocsp: &[u8],
        agora: UnixTime,
    ) -> Result<ServerCertVerified, rustls::Error> {
        match self.da_casa.get(nome.to_str().as_ref()) {
            Some(c) if c == dele => Ok(ServerCertVerified::assertion()),
            _ => self.publicos.verify_server_cert(dele, meio, nome, ocsp, agora),
        }
    }

    // A prova de que quem atende tem a chave do certificado é sempre exigida.
    fn verify_tls12_signature(&self, m: &[u8], c: &CertificateDer<'_>, d: &DigitallySignedStruct) -> Result<HandshakeSignatureValid, rustls::Error> {
        self.publicos.verify_tls12_signature(m, c, d)
    }

    fn verify_tls13_signature(&self, m: &[u8], c: &CertificateDer<'_>, d: &DigitallySignedStruct) -> Result<HandshakeSignatureValid, rustls::Error> {
        self.publicos.verify_tls13_signature(m, c, d)
    }

    fn supported_verify_schemes(&self) -> Vec<SignatureScheme> {
        self.publicos.supported_verify_schemes()
    }
}

/// O mesmo que o reqwest já usava. O aviso é por não ter ainda a troca de chaves pós-quântica.
#[allow(deprecated)]
pub(crate) fn cripto() -> Arc<CryptoProvider> {
    Arc::new(rustls::crypto::ring::default_provider())
}

fn conferente(pasta: Option<&Path>) -> Result<Confere, String> {
    let raizes = RootCertStore { roots: webpki_roots::TLS_SERVER_ROOTS.to_vec() };
    let publicos = WebPkiServerVerifier::builder_with_provider(Arc::new(raizes), cripto()).build().map_err(|e| e.to_string())?;
    let mut da_casa = HashMap::new();
    for item in pasta.and_then(|p| std::fs::read_dir(p).ok()).into_iter().flatten().flatten() {
        let arquivo = item.path();
        if arquivo.extension().is_none_or(|e| e != "crt") {
            continue;
        }
        let Some(nome) = arquivo.file_stem().and_then(|n| n.to_str()) else { continue };
        // Um arquivo estragado não derruba o serviço: aquele sistema só segue sem ser aceito.
        match CertificateDer::from_pem_file(&arquivo) {
            Ok(c) => {
                da_casa.insert(nome.to_owned(), c);
            }
            Err(e) => eprintln!("certificados: {}: {e}", arquivo.display()),
        }
    }
    Ok(Confere { publicos, da_casa })
}

pub fn tls(pasta: Option<&Path>) -> Result<ClientConfig, String> {
    let confere = conferente(pasta)?;
    Ok(ClientConfig::builder_with_provider(cripto())
        .with_safe_default_protocol_versions()
        .map_err(|e| e.to_string())?
        .dangerous()
        .with_custom_certificate_verifier(Arc::new(confere))
        .with_no_client_auth())
}

#[cfg(test)]
mod testes {
    use super::*;

    const PASTA: &str = concat!(env!("CARGO_MANIFEST_DIR"), "/tests/dados");

    fn aceita(pasta: Option<&str>, nome: &'static str, mexe: impl Fn(&mut Vec<u8>)) -> bool {
        let mut c = CertificateDer::from_pem_file(format!("{PASTA}/sistema.teste.crt")).unwrap().to_vec();
        mexe(&mut c);
        conferente(pasta.map(Path::new))
            .unwrap()
            .verify_server_cert(&c.into(), &[], &nome.try_into().unwrap(), &[], UnixTime::now())
            .is_ok()
    }

    #[test]
    fn o_da_casa_so_vale_no_endereco_dele_e_igual_ao_guardado() {
        assert!(aceita(Some(PASTA), "sistema.teste", |_| ()));
        assert!(!aceita(Some(PASTA), "outro.teste", |_| ()), "outro endereço");
        assert!(!aceita(Some(PASTA), "sistema.teste", |c| *c.last_mut().unwrap() ^= 1), "outro certificado");
        assert!(!aceita(None, "sistema.teste", |_| ()), "sem a pasta, só os públicos");
        assert!(!aceita(Some("/nao/existe"), "sistema.teste", |_| ()), "pasta que não existe");
    }
}
