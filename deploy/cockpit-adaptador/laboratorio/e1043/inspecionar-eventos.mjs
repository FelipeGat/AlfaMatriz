import { criarAdmin } from '/app/deploy/cockpit-adaptador/laboratorio/kc.mjs';
const a = criarAdmin({ usuario: process.env.ADMIN_USER, senha: process.env.ADMIN_PASS });
const r = await a.chamar('GET', a.r('/events?max=100'));
const contagens = {};
for (const e of r.corpo) if (['INTROSPECT_TOKEN','INTROSPECT_TOKEN_ERROR'].includes(e.type)) {
 const k = JSON.stringify({ tipo: e.type, erro: e.error ?? null });
 contagens[k] = (contagens[k] ?? 0) + 1;
}
console.log(JSON.stringify(contagens));
