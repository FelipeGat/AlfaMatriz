// Usabilidade no iPhone 16 (393×852, WebKit): Central de IA e Suporte WhatsApp.
//
// O CSS do celular não se prova com PHPUnit (ver tests/Feature/Redesign/CelularTest.php),
// então este roteiro abre as telas num WebKit de verdade, com o viewport e o toque do
// iPhone 16, e falha (saída 1) se algo estourar a largura, ficar sob a barra de abas ou
// não puder ser alcançado. Precisa de dados: ao menos uma conversa no Suporte.
//
// Uso (a conta precisa dos perfis Administrador e Central de IA):
//   BASE=http://127.0.0.1:8099 EMAIL=... SENHA=... node tests/Mobile/iphone16.mjs
// O pacote `playwright` não é do projeto: rode numa imagem que o tenha
// (mcr.microsoft.com/playwright, com `npm i playwright` antes) e `OUT=<pasta>` guarda os prints.
import { webkit } from 'playwright';

const { BASE = 'http://127.0.0.1:8099', EMAIL, SENHA, OUT = '' } = process.env;
const falhas = [];
const confere = (ok, msg) => { console.log((ok ? 'ok     ' : 'FALHOU ') + msg); if (!ok) falhas.push(msg); };

const nav = await webkit.launch();
const ctx = await nav.newContext({
  viewport: { width: 393, height: 852 }, deviceScaleFactor: 3, isMobile: true, hasTouch: true,
  userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1',
});
const p = await ctx.newPage();
const print = (nome) => OUT ? p.screenshot({ path: `${OUT}/${nome}.png` }) : null;

// Nada do conteúdo (fora de faixas que rolam de lado de propósito) pode passar da borda direita.
const estouros = () => p.evaluate(() => [...document.querySelectorAll('main *, main')].filter((e) => {
  const r = e.getBoundingClientRect();
  return r.width > 0 && r.right > innerWidth + 1 && !e.closest('[class*="overflow-x"]') && getComputedStyle(e).position !== 'fixed';
}).slice(0, 3).map((e) => `${e.tagName}.${String(e.className).slice(0, 40)}`));
const largura = () => p.evaluate(() => Math.max(document.documentElement.scrollWidth, document.body.scrollWidth));
// Depois de rolar até o elemento, a base dele fica acima do topo da barra de abas?
const alcancavel = (sel) => p.evaluate(async (s) => {
  const e = document.querySelector(s); if (!e) return null;
  e.scrollIntoView({ block: 'center' }); await new Promise((r) => setTimeout(r, 200));
  const a = document.querySelector('.abas-celular')?.getBoundingClientRect().top ?? innerHeight;
  const r = e.getBoundingClientRect();
  return r.top >= 0 && r.bottom <= a + 0.5;
}, sel);

await p.goto(`${BASE}/login`);
await p.fill('#email', EMAIL); await p.fill('#password', SENHA);
await Promise.all([p.waitForNavigation(), p.click('button[type=submit]')]);

// ── Suporte WhatsApp ────────────────────────────────────────────────
await p.goto(`${BASE}/suporte/whatsapp`); await p.waitForTimeout(1200);
confere(await largura() <= 393, `Suporte/lista: página não passa de 393px (${await largura()}px)`);
confere((await estouros()).length === 0, `Suporte/lista: nenhum elemento estoura a direita ${JSON.stringify(await estouros())}`);
await print('suporte-1-lista');
const filtrosVisiveis = () => p.locator('form select').first().isVisible();
confere(!(await filtrosVisiveis()), 'Suporte/lista: filtros começam recolhidos');
await p.getByRole('button', { name: 'Filtros' }).click(); await p.waitForTimeout(300);
confere(await filtrosVisiveis(), 'Suporte/lista: botão Filtros abre os filtros');
confere(await largura() <= 393, 'Suporte/filtros abertos: sem rolagem lateral');
await print('suporte-2-filtros');
await p.getByRole('button', { name: 'Filtros' }).click();

const primeira = p.locator('ul a[href*="/suporte/whatsapp/"]').first();
await primeira.tap(); await p.waitForLoadState(); await p.waitForTimeout(1000);
confere(/\/suporte\/whatsapp\/\d+/.test(p.url()), 'Suporte/conversa: tocar na linha abre a conversa');
confere(await largura() <= 393, `Suporte/conversa: página não passa de 393px (${await largura()}px)`);
confere((await estouros()).length === 0, `Suporte/conversa: nenhum elemento estoura a direita ${JSON.stringify(await estouros())}`);
confere(!(await p.locator('ul.divide-y').first().isVisible().catch(() => false)), 'Suporte/conversa: a lista some (lista/detalhe, não empilhado)');
confere(await alcancavel('#texto-resposta'), 'Suporte/conversa: a caixa de resposta é alcançável, acima da barra de abas');
await print('suporte-3-conversa');
await p.locator('section a.lg\\:hidden').tap(); await p.waitForLoadState(); await p.waitForTimeout(600);
confere(/\/suporte\/whatsapp\/?(\?.*)?$/.test(p.url()), 'Suporte/conversa: "‹ Conversas" volta para a lista');

// ── Central de IA ───────────────────────────────────────────────────
await p.goto(`${BASE}/central-ia`); await p.waitForTimeout(1500);
const cockpit = () => p.evaluate(() => { const c = document.querySelector('[data-central-ia]').getBoundingClientRect(); const a = document.querySelector('.abas-celular').getBoundingClientRect().top; return { top: c.top, bottom: c.bottom, h: c.height, abas: a }; });
let c = await cockpit();
confere(c.bottom <= c.abas, `Central/aberta: o cockpit termina acima da barra de abas (${Math.round(c.bottom)} ≤ ${Math.round(c.abas)})`);
confere(await largura() <= 393, 'Central/aberta: sem rolagem lateral');
confere(await alcancavel('[data-central-ia] textarea'), 'Central/aberta: a caixa de mensagem é alcançável');
await print('central-1-aberta');
// Teclado do iPhone aberto: a janela perde ~336px de altura.
await p.setViewportSize({ width: 393, height: 516 }); await p.waitForTimeout(600);
c = await cockpit();
confere(c.h >= 448, `Central/teclado: a conversa não é esmagada (cockpit ${Math.round(c.h)}px ≥ 448px)`);
confere(await alcancavel('[data-central-ia] textarea'), 'Central/teclado: a caixa de mensagem é alcançável');
await print('central-2-teclado');

await nav.close();
console.log(falhas.length ? `\n${falhas.length} verificação(ões) falharam.` : '\nTodas as verificações passaram.');
process.exit(falhas.length ? 1 : 0);
