//! Um AlfaMonitor de mentira para a demonstração: nomes fictícios, no volume da produção em
//! 24/12/2026 (5 servidores, 9 sistemas, uns 50 aparelhos). Só o que tem hora sai do relógio.

use chrono::{Days, TimeZone};
use chrono_tz::America::Sao_Paulo;
use serde_json::{Value, json};

use crate::dominio::Instante;
use crate::monitor::{Aberto, Alertas, DoQue, EventoRecebido, FONTES, Recorte, Rota};

const MIN: i64 = 60;
const HORA: i64 = 3600;
const DIA: i64 = 86400;
const GB: f64 = 1_073_741_824.0;

const CLIENTES: [&str; 18] = [
    "Academia Corpo Vivo", "Colégio Horizonte", "Condomínio Jardim Real", "Studio Movimento", "Escola Monte Verde",
    "Clube Náutico Sul", "Academia Ponto Forte", "Edifício Aurora", "Colégio Santa Rita", "Box Maré Alta",
    "Condomínio das Palmeiras", "Instituto Caminhos", "Academia Vértice", "Hospital São Bento", "Faculdade do Litoral",
    "Parque Industrial Norte", "Residencial Ipê", "Centro Esportivo Barra",
];
const SERVIDORES: [&str; 5] = ["CONTROLE VPS", "GINÁSIO VPS", "GESTÃO VPS", "JORNADA VPS", "SAÚDE VPS"];
const SISTEMAS: [&str; 9] =
    ["Site", "Controle", "Ginásio", "Gestão", "Jornada", "Saúde", "Escola", "Backup da Saúde", "Portal do cliente"];
const COMPRIDO: &str = "Associação Beneficente dos Moradores e Amigos do Conjunto Residencial Professor Albuquerque de Vasconcelos (Unidade Vila Nova Esperança)";

fn iso(em: Instante) -> String {
    Sao_Paulo.timestamp_opt(em, 0).unwrap().to_rfc3339()
}

fn slug(nome: &str) -> String {
    nome.to_lowercase().replace(' ', "-").replace(['á', 'ã', 'â'], "a").replace('ú', "u")
}

/// Um número que parece sorteado, sempre o mesmo para o mesmo lugar.
fn n(semente: usize, ate: usize) -> usize {
    (semente.wrapping_mul(2_654_435_761) >> 7) % ate
}

fn nome(i: usize, pior: bool) -> &'static str {
    if pior && i.is_multiple_of(3) { COMPRIDO } else { CLIENTES[i % CLIENTES.len()] }
}

/// Um traço a cada 30 minutos nas últimas 24 horas. `fora` são os últimos que estão no chão.
fn barra(semente: usize, fora: usize, agora: Instante) -> Value {
    let pontos: Vec<Value> = (0..48)
        .map(|i| {
            let estado = match () {
                () if i >= 48 - fora.min(48) => "down",
                () if fora < 48 && n(semente * 50 + i, 41) == 0 => "parcial",
                () if fora < 48 && n(semente * 77 + i, 97) == 0 => "down",
                () if semente % 11 == 3 && i < 5 => "sem_dado",
                () => "up",
            };
            json!({ "inicio": iso(agora - (48 - i as i64) * 30 * MIN), "estado": estado })
        })
        .collect();
    json!({ "balde_min": 30, "pontos": pontos })
}

fn servidor(i: usize, agora: Instante, pior: bool) -> Value {
    let cpu = [7.4, 12.9, 71.8, 3.1, 22.6][i] + if pior { 28.0 } else { 0.0 };
    let mem = [34.6, 35.2, 58.8, 28.1, 91.4][i];
    let total = 8.0 * GB;
    json!({
        "nome": if pior && i == 1 { COMPRIDO } else { SERVIDORES[i] }, "slug": slug(SERVIDORES[i]), "online": !(pior && i == 3), "agente": i != 4,
        "sev": (["ok", "ok", "warn", "ok", "crit"][i]),
        "cpu_pct": cpu, "cpu_stat": { "media_24h_pct": cpu * 0.8, "pico_1h_pct": (cpu * 2.4_f64).min(99.7) },
        "mem_pct": mem, "mem_total_bytes": total, "mem_usada_bytes": total * mem / 100.0,
        "disco_pct": ([41.0, 42.3, 62.9, 31.1, 78.4][i]), "disco_total_bytes": 99.0 * GB, "disco_usado_bytes": ([40.6, 41.9, 62.3, 30.8, 77.6][i] * GB),
        "load": [0.41 + i as f64 * 0.3, 0.36, 0.3], "steal_pct": ([2.2, 8.0, 14.8, 3.6, 0.0][i]),
        "vps": if i == 4 { Value::Null } else { json!({ "hostname": format!("{}.exemplo.com.br", slug(SERVIDORES[i]).replace("-vps", "")),
            "estado": if pior && i == 3 { "Parada" } else { "Rodando" }, "estado_tipo": if pior && i == 3 { "erro" } else { "ok" },
            "banda_pct": ([8.2, 12.6, 31.0, 1.4][i]), "banda_cota_bytes": 8000.0 * GB, "banda_usada_bytes": ([654.0, 1008.0, 2480.0, 112.0][i] * GB) }) },
        "discos": [{ "ponto": "/", "pct": ([41.0, 42.3, 62.9, 31.1, 78.4][i]), "total_bytes": 99.0 * GB, "usado_bytes": ([40.6, 41.9, 62.3, 30.8, 77.6][i] * GB) },
                   { "ponto": "/var/copias", "pct": 93.2, "total_bytes": 250.0 * GB, "usado_bytes": 233.0 * GB }],
        "serie_1h": { "balde_min": 1, "pontos": (0..60).map(|m| json!({ "t": iso(agora - (59 - m) * MIN),
            "cpu": (cpu + n(m as usize * 7 + i, 23) as f64 - 6.0 + if m == 37 { 24.0 } else { 0.0 }).clamp(0.4, 100.0),
            "mem": mem + n(m as usize + i, 9) as f64 / 10.0 })).collect::<Vec<_>>() },
        "processos": if i == 4 { json!([]) } else { json!([
            { "comando": "/usr/sbin/mysqld --datadir=/var/lib/mysql", "usuario": "mysql", "pid": 1284, "cpu_pct": cpu * 0.5, "mem_pct": 18.4 },
            { "comando": "java -Xmx2g -jar /srv/app/servidor.jar --spring.profiles.active=producao --server.port=8080", "usuario": "app", "pid": 20871, "cpu_pct": cpu * 0.3, "mem_pct": 24.9 },
            { "comando": "nginx: worker process", "usuario": "www-data", "pid": 902, "cpu_pct": 0.6, "mem_pct": 0.8 },
            { "comando": "/usr/bin/python3 /opt/agente/coletar.py", "usuario": "root", "pid": 611, "cpu_pct": 0.3, "mem_pct": 0.6 }]) },
    })
}

struct Aparelho {
    fora_ha: Option<i64>,
    valor: Value,
}

/// Os aparelhos do cliente `c`: uns inteiros no ar, uns com um fora, uns todos fora há dias.
fn aparelhos(c: usize, agora: Instante, pior: bool) -> Vec<Aparelho> {
    let quantos = if pior && c == 1 { 24 } else { 1 + n(c * 13 + 5, 5) };
    (0..quantos)
        .map(|a| {
            let fora_ha = match c % 6 {
                1 => Some(3 * DIA + c as i64 * HORA),
                3 if a == 0 => Some(47 * MIN),
                4 if a + 1 == quantos => Some(26 * DIA),
                _ => None,
            };
            let s = c * 31 + a;
            let fora_na_barra = fora_ha.map_or(0, |f| (f / (30 * MIN)).max(1) as usize);
            let nomes = ["Entrada principal", "Catraca 1", "Catraca 2", "Portão da garagem", "Leitor facial da recepção"];
            Aparelho {
                fora_ha,
                valor: json!({
                    "id": s, "nome": if pior && a == 0 { COMPRIDO } else { nomes[a % 5] },
                    "modelo": (["controlid_idface", "controlid_idblock", "intelbras_ss5530"][n(s, 3)]), "ip": format!("192.0.2.{}", 10 + s % 240),
                    "estado": if fora_ha.is_some() { "offline" } else { "online" }, "ultimo_ping": iso(agora - fora_ha.unwrap_or(8 + n(s, 50) as i64)),
                    "ping_ms": if fora_ha.is_some() { Value::Null } else { (3 + n(s, 90)).into() },
                    "pct_no_ar_24h": fora_ha.map_or(100.0 - n(s, 40) as f64 / 100.0, |f| (100.0 - f as f64 / DIA as f64 * 100.0).max(0.0)),
                    "sino": !s.is_multiple_of(5), "barra": barra(s, fora_na_barra, agora),
                }),
            }
        })
        .collect()
}

/// Os clientes de cada fonte, pelo número deles.
fn da_fonte(fonte: &str) -> std::ops::Range<usize> {
    match FONTES.iter().position(|f| *f == fonte) {
        Some(0) => 0..10,
        Some(1) => 10..16,
        _ => 16..18,
    }
}

fn cliente_no_acesso(c: usize, agora: Instante, pior: bool) -> Value {
    let lista = aparelhos(c, agora, pior);
    let online = lista.iter().filter(|a| a.fora_ha.is_none()).count();
    json!({
        "cliente_id": c + 1, "nome": nome(c, pior), "online": online, "total": lista.len(),
        "acessos_hoje": if online == 0 { 0 } else { 20 + n(c, 400) }, "negados_hoje": n(c, 12),
        "horario": if c % 6 == 4 { json!("seg a sex, 07:00–18:00") } else { Value::Null }, "fechado_agora": c % 6 == 4,
        "aparelhos": lista.into_iter().map(|a| a.valor).collect::<Vec<_>>(),
    })
}

fn fonte(nome: &str, agora: Instante, pior: bool) -> Value {
    let clientes: Vec<Value> = da_fonte(nome).map(|c| cliente_no_acesso(c, agora, pior)).collect();
    let soma = |campo: &str| clientes.iter().filter_map(|c| c[campo].as_u64()).sum::<u64>();
    let hoje = soma("acessos_hoje");
    json!({
        "fonte": nome, "online": soma("online"), "total": soma("total"), "coleta": if pior && nome == "AlfaGym" { "erro" } else { "ok" },
        "ultima_coleta": iso(agora - 70), "hoje": { "liberados": hoje, "negados": soma("negados_hoje") },
        "totais": { "hoje": { "liberados": hoje, "negados": soma("negados_hoje") }, "d7": { "liberados": hoje * 6 + 41, "negados": 58 },
                    "d30": { "liberados": hoje * 25 + 173, "negados": 662 } },
        "clientes": clientes,
    })
}

fn gravidade(online: u64, total: u64) -> &'static str {
    match online {
        0 => "crit",
        x if x < total => "warn",
        _ => "ok",
    }
}

fn da_lista(c: usize, agora: Instante, pior: bool) -> Value {
    let a = cliente_no_acesso(c, agora, pior);
    let (online, total) = (a["online"].as_u64().unwrap(), a["total"].as_u64().unwrap());
    let fonte = FONTES[(0..3).find(|i| da_fonte(FONTES[*i]).contains(&c)).unwrap()];
    json!({ "id": format!("auto{c:04}"), "nome": a["nome"], "acesso": [{ "fonte": fonte, "cliente_id": c + 1 }], "fontes": [fonte], "horario": a["horario"],
        "sev": gravidade(online, total), "dispositivos_online": online, "dispositivos_total": total,
        "acessos_hoje": a["acessos_hoje"], "negados_hoje": a["negados_hoje"], "servidores": usize::from(c == 0), "monitores": usize::from(c == 0) * 2 })
}

fn incidentes(agora: Instante, dias: Option<u32>, sev: Option<&str>, pior: bool) -> Vec<Value> {
    let mut lista = Vec::new();
    for c in 0..CLIENTES.len() {
        let da = da_lista(c, agora, pior);
        for (i, a) in aparelhos(c, agora, pior).iter().enumerate() {
            let s = c * 31 + i;
            let mut por = |inicio: i64, dura: Option<i64>| {
                lista.push(json!({ "id": lista.len() + 1, "aberto": dura.is_none(), "sev": if da["sev"] == "crit" { "crit" } else { "warn" }, "tipo": "dispositivos",
                    "origem": da["acesso"][0]["fonte"], "nome": a.valor["nome"], "inicio": iso(inicio), "fim": dura.map(|d| iso(inicio + d)),
                    "duracao_s": dura.unwrap_or(agora - inicio), "recorrencia_7d": n(s, 9), "cliente": { "id": da["id"], "nome": da["nome"], "acesso": da["acesso"] } }));
            };
            match (dias, a.fora_ha) {
                (None, Some(f)) => por(agora - f, None),
                (Some(d), _) => {
                    for k in 0..n(s, 3) + d as usize / 10 {
                        por(agora - (HORA + n(s * 9 + k, d as usize * 86000) as i64), Some(90 + n(s + k, 9000) as i64));
                    }
                }
                _ => {}
            }
        }
    }
    let inicio = agora - 2 * DIA;
    lista.push(json!({ "id": 9999, "aberto": true, "sev": "crit", "tipo": "disponibilidade", "origem": "HTTP", "nome": SISTEMAS[7],
        "inicio": iso(inicio), "fim": null, "duracao_s": agora - inicio, "recorrencia_7d": 2, "cliente": null }));
    lista.retain(|i| sev.is_none_or(|s| i["sev"] == s));
    lista
}

pub fn dados(rota: &Rota, agora: Instante, pior: bool) -> Option<Value> {
    let clientes = || (0..CLIENTES.len()).map(|c| da_lista(c, agora, pior));
    let mut d = match rota {
        Rota::Geral => {
            let fontes: Vec<Value> = FONTES.iter().map(|f| fonte(f, agora, pior)).collect();
            let soma = |campo: &str| fontes.iter().filter_map(|f| f[campo].as_u64()).sum::<u64>();
            let mut atencao = vec![json!({ "sev": "crit", "tipo": "disponibilidade", "nome": SISTEMAS[7], "detalhe": "HTTP · https://saude.exemplo.com.br/api/backup · já caiu 2x nos últimos 7d", "desde": iso(agora - 2 * DIA), "ref": {} }),
                json!({ "sev": "warn", "tipo": "disponibilidade", "nome": SERVIDORES[4], "detalhe": "memória em 91,4%", "desde": iso(agora - 5 * HORA), "ref": { "servidor": "saude-vps" } })];
            atencao.extend(clientes().filter(|c| c["sev"] != "ok").map(|c| json!({ "sev": c["sev"], "tipo": "dispositivos", "nome": c["nome"],
                "detalhe": format!("{}/{} online", c["dispositivos_online"], c["dispositivos_total"]), "desde": iso(agora - 3 * DIA), "ref": { "cliente": c["id"], "acesso": c["acesso"] } })));
            atencao.sort_by_key(|a| a["sev"] != "crit");
            let crit = atencao.iter().filter(|a| a["sev"] == "crit").count();
            json!({
                "topo": { "servidores_online": if pior { 4 } else { 5 }, "servidores_total": 5, "monitores_no_ar": 8, "monitores_total": 9,
                    "dispositivos_online": soma("online"), "dispositivos_total": soma("total"),
                    "acessos_hoje": fontes.iter().filter_map(|f| f["hoje"]["liberados"].as_u64()).sum::<u64>() * if pior { 98_765 } else { 1 },
                    "atencao_crit": crit, "atencao_warn": atencao.len() - crit },
                "atencao": atencao, "servidores": (0..5).map(|i| servidor(i, agora, pior)).collect::<Vec<_>>(),
                "disponibilidade": SISTEMAS.iter().enumerate().map(|(i, nome)| { let fora = i == 7; json!({
                    "nome": if pior && i == 2 { COMPRIDO } else { nome }, "tipo": "HTTP", "alvo": format!("https://{}.exemplo.com.br/", slug(nome).replace("-", ".")),
                    "estado": if fora { "down" } else if i == 3 { "lento" } else { "up" }, "resp_ms": if fora { Value::Null } else { (180 + n(i, 400)).into() },
                    "media_24h_ms": 240 + n(i, 200), "pct_no_ar_24h": if fora { 0.0 } else { 100.0 - n(i, 20) as f64 / 100.0 },
                    "pct_no_ar_30d": if fora { 92.95 } else { 99.98 }, "barra": barra(400 + i, if fora { 48 } else { 0 }, agora) }) }).collect::<Vec<_>>(),
                "acesso": fontes,
            })
        }
        Rota::Hostinger => json!({ "configurada": true, "erro_integracao": if pior { json!("a API da Hostinger recusou o acesso (401)") } else { Value::Null },
            "assinaturas": ([("jornada", 6), ("ginasio", 6), ("gestao", 14), ("controle", 25), ("saude", 30)].map(|(nome, dias)| json!({ "nome": format!("{nome}.exemplo.com.br"),
                "plano": "KVM 2", "dias": dias, "renovacao_automatica": false, "vence_em": iso(agora + dias * DIA) }))),
            "dominios": [{ "nome": "exemplo.com.br", "dias": 212, "renovacao_automatica": true, "vence_em": iso(agora + 212 * DIA) }] }),
        Rota::Acesso(f) => json!({ "fontes": [fonte(f, agora, pior)] }),
        Rota::Servidor(s) => servidor(SERVIDORES.iter().position(|n| slug(n) == *s)?, agora, pior),
        Rota::Clientes => json!({ "clientes": clientes().collect::<Vec<_>>() }),
        Rota::Cliente(id) => {
            let c = clientes().position(|c| format!("{}:{}", c["fontes"][0].as_str().unwrap(), c["acesso"][0]["cliente_id"]) == *id)?;
            let a = cliente_no_acesso(c, agora, pior);
            let hoje = Sao_Paulo.timestamp_opt(agora, 0).unwrap().date_naive();
            let quedas: Vec<Value> = (0..n(c, 6)).map(|k| { let ini = agora - (HORA + n(c * 5 + k, 600_000) as i64); let d = 200 + n(k + c, 12000) as i64;
                json!({ "aparelho": a["aparelhos"][0]["nome"], "inicio": iso(ini), "fim": iso(ini + d), "duracao_s": d }) }).collect();
            json!({ "nome": a["nome"], "horario": a["horario"], "dispositivos_online": a["online"], "dispositivos_total": a["total"],
                "acessos": { "hoje": { "liberados": a["acessos_hoje"], "negados": a["negados_hoje"] }, "d7": { "liberados": 1822, "negados": 93 }, "d30": { "liberados": 7984, "negados": 235 } },
                "pct_no_ar_24h": 99.14, "pct_no_ar_7d": 96.81, "quedas_24h": 1, "quedas_7d": quedas.len(), "quedas_descontadas_7d": 2,
                // Domingo a academia fecha: o dia não vem.
                "serie_30d": (0..30_u64).filter(|k| k % 7 != 3).map(|k| json!({ "dia": hoje - Days::new(k), "liberados": 180 + n(k as usize + c, 190), "negados": n(k as usize * 3 + c, 28) })).collect::<Vec<_>>(),
                "aparelhos": a["aparelhos"].as_array().unwrap().iter().map(|x| json!({ "id": x["id"], "nome": x["nome"], "fonte": da_lista(c, agora, pior)["fontes"][0], "estado": x["estado"],
                    "pct_no_ar_24h": x["pct_no_ar_24h"], "pct_no_ar_7d": 97.3, "quedas_7d": 2 })).collect::<Vec<_>>(),
                "quedas_lista_7d": quedas, "servidores": if c == 0 { json!([{ "nome": SERVIDORES[0], "slug": "controle-vps", "online": true, "sev": "ok" }]) } else { json!([]) },
                "monitores": if c == 0 { json!([{ "nome": "Controle", "estado": "up" }, { "nome": "Portal do cliente", "estado": "lento" }]) } else { json!([]) } })
        }
        Rota::Incidentes { dias, sev } => json!({ "incidentes": incidentes(agora, *dias, *sev, pior) }),
        Rota::Relatorio(_) => {
            let medida = |m: f64, p: f64| json!({ "media_pct": m, "pico_pct": p, "pico_em": "19/12 11:07" });
            json!({
                "resumo": { "saude_geral": 93, "disponibilidade_media_pct": 92.95, "fora_do_ar_s": 381_600, "incidentes": 6, "monitores_total": 9, "resposta_media_ms": 307,
                    "servidores_saudaveis": 4, "servidores_total": 5, "servidores_atencao": 1, "servidores_criticos": 0 },
                "servidores": (0..5).map(|i| json!({ "nome": SERVIDORES[i], "slug": slug(SERVIDORES[i]), "online": true, "saude": ([100, 100, 93, 100, 72][i]), "amostras": 27_253 - i * 611,
                    "cpu": medida(10.1 + i as f64, 83.3), "mem": medida(39.6, 48.3), "disco": medida(43.1, 45.0), "steal": if i == 4 { Value::Null } else { medida(9.5, 71.7) } })).collect::<Vec<_>>(),
                "disponibilidade": SISTEMAS.iter().enumerate().map(|(i, nome)| { let fora = i == 7; json!({ "nome": nome, "alvo": format!("https://{}.exemplo.com.br/", slug(nome).replace('-', ".")),
                    "pct_no_ar": if fora { 36.8 } else { 99.99 - i as f64 / 100.0 }, "slo_pct": 99.9, "orcamento_usado_pct": if fora { 6320.0 } else { i as f64 * 13.0 },
                    "quedas": if fora { 2 } else { i % 2 }, "fora_do_ar_s": if fora { 381_600 } else { i % 2 * 360 }, "mttr_s": 360, "media_ms": 240 + n(i, 200) }) }).collect::<Vec<_>>(),
                "dispositivos": FONTES.map(|f| { let v = fonte(f, agora, pior); json!({ "fonte": f, "online": v["online"], "total": v["total"], "offline_agora":
                    v["clientes"].as_array().unwrap().iter().flat_map(|c| c["aparelhos"].as_array().unwrap().iter().filter(|a| a["estado"] == "offline")
                        .map(|a| json!({ "aparelho": a["nome"], "cliente": c["nome"] }))).collect::<Vec<_>>() }) }),
                "incidentes": (0..6).map(|i| { let ini = agora - (i + 1) * 25 * HORA; json!({ "monitor": SISTEMAS[if i == 0 { 7 } else { i as usize }], "http": if i % 2 == 0 { json!(502) } else { Value::Null },
                    "inicio": iso(ini), "fim": if i == 0 { Value::Null } else { iso(ini + 340).into() }, "duracao_s": 340 }) }).collect::<Vec<_>>(),
                "recomendacoes": [
                    { "severidade": "critical", "categoria": "Disponibilidade", "titulo": "Backup da Saúde fora do ar", "escopo": "Backup da Saúde", "confianca": "High", "detalhe": "O endereço não responde desde anteontem.",
                      "evidencias": ["2 quedas no período", "Fora do ar por 4 d 10 h"], "acao": "Confira se a rotina de cópia ainda está de pé no servidor." },
                    { "severidade": "warning", "categoria": "Desempenho", "titulo": "Memória perto do limite", "escopo": "SAÚDE VPS", "confianca": "Medium", "detalhe": "A memória passou de 90% em boa parte do período.",
                      "evidencias": ["Média de 91,4%"], "acao": "Reveja o tamanho da VPS ou o que mais consome memória." }],
            })
        }
    };
    d["gerado_em"] = iso(agora - 4).into();
    Some(d)
}

pub fn alertas(r: &Recorte, agora: Instante, pior: bool) -> Alertas {
    let kinds = ["device", "hostinger", "monitor", "metric", "source"];
    let do_que = |i: usize| {
        let kind = kinds[if i.is_multiple_of(3) { n(i, 5) } else { 0 }];
        DoQue {
            nome: match kind {
                "device" if pior && i.is_multiple_of(4) => COMPRIDO.into(),
                "device" => format!("Catraca {}", 1 + i % 4),
                "hostinger" => "jornada.exemplo.com.br".into(),
                "monitor" => SISTEMAS[i % 9].into(),
                "metric" => SERVIDORES[i % 5].into(),
                _ => FONTES[i % 3].into(),
            },
            kind: kind.into(),
            entity: match kind {
                "device" => format!("AlfaControl:{}", 20 + i),
                "hostinger" => "venc:subscription:Ab12Cd34Ef56".into(),
                _ => format!("{kind}:{i}"),
            },
            link: Some("https://monitor.exemplo.com.br/aparelhos".into()),
        }
    };
    let serve = |q: &DoQue| r.kind.is_empty() || q.kind == r.kind;
    let gravidade = |i: usize| if i % 7 == 6 { "warning" } else { "critical" }.to_owned();
    let mut abertos: Vec<Aberto> = (0..28)
        .map(|i| Aberto {
            id: i as u64 + 1,
            o_que: do_que(i),
            cliente: (kinds[0] == do_que(i).kind).then(|| nome(i, pior).into()),
            gravidade: gravidade(i),
            detalhe: Some(format!("{} está offline há 5 min · AlfaControl", do_que(i).nome)),
            caiu_em: Some(agora - (60 - 2 * i as i64) * DIA),
            avisado_em: Some(agora - (i as i64 + 1) * HORA),
        })
        .collect();
    abertos.sort_by_key(|a| a.gravidade != "critical");
    let (fora, criticos) = (abertos.len() as i64, abertos.iter().filter(|a| a.gravidade == "critical").count() as i64);
    abertos.retain(|a| serve(&a.o_que));
    let dias: i64 = r.periodo.parse().unwrap_or(7);
    let todos: Vec<EventoRecebido> = (0..dias as usize * 21)
        .map(|i| {
            let em = agora - 20 * MIN - i as i64 * 68 * MIN;
            let voltou = i % 2 == 0;
            EventoRecebido {
                id: i as u64 + 1,
                o_que: do_que(i),
                em: Some(em),
                voltou,
                lembrete: i % 9 == 5,
                fora_de_ordem: i % 13 == 4,
                caiu_em: (voltou && i % 14 != 0).then(|| em - (3 + n(i, 400) as i64) * MIN),
                gravidade: gravidade(i),
                detalhe: Some("O aparelho parou de responder ao ping.".into()),
            }
        })
        .filter(|e| serve(&e.o_que) && (r.lembretes == "1" || !e.lembrete))
        .collect();
    let paginas = todos.len().div_ceil(30) as i64;
    let pagina = r.pagina.parse().unwrap_or(1).clamp(1, paginas.max(1));
    Alertas {
        ligado: true,
        ultimo_recebido: Some(agora - 20 * MIN),
        fora,
        criticos,
        quedas_7d: 144,
        voltas_24h: 13,
        abertos,
        total: todos.len() as i64,
        eventos: todos.into_iter().skip((pagina as usize - 1) * 30).take(30).collect(),
        pagina,
        paginas,
    }
}
