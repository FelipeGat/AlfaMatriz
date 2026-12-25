/** Perto da borda, o que estiver debaixo do ponteiro rola sozinho. Chame a cada quadro de animação. */
export function rolarNaBorda(x: number, y: number) {
    const quanto = (antes: number, depois: number) => {
        const borda = 56;
        if (Math.min(antes, depois) >= borda) return 0;
        const passo = Math.ceil(18 * (1 - Math.max(0, Math.min(antes, depois)) / borda));
        return antes < depois ? -passo : passo;
    };
    let rolouX = false;
    let rolouY = false;
    for (let el = document.elementFromPoint(x, y); el && !(rolouX && rolouY); el = el.parentElement) {
        const pagina = el === document.scrollingElement;
        const estilo = getComputedStyle(el);
        const r = pagina ? { left: 0, top: 0, right: innerWidth, bottom: innerHeight } : el.getBoundingClientRect();
        const antes = [el.scrollLeft, el.scrollTop];
        if (!rolouY && (pagina || /auto|scroll/.test(estilo.overflowY))) {
            el.scrollTop += quanto(y - r.top, r.bottom - y);
            rolouY = el.scrollTop !== antes[1];
        }
        if (!rolouX && (pagina || /auto|scroll/.test(estilo.overflowX))) {
            el.scrollLeft += quanto(x - r.left, r.right - x);
            rolouX = el.scrollLeft !== antes[0];
        }
    }
}
