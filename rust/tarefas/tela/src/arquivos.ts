// Os limites são os do servidor de hoje: 12 MB por arquivo e 15 MB por envio.
const MB = 1024 * 1024;
export const POR_ARQUIVO = 12 * MB;
export const POR_ENVIO = 15 * MB;
export const POR_VEZ = 3;
export const IMAGENS = '.jpg,.jpeg,.png,.gif,.webp';
export const TUDO = `${IMAGENS},.pdf,.txt,.log,.csv,.xls,.xlsx`;

const ehImagem = (a: File) => a.type.startsWith('image/');

async function reduzir(arquivo: File): Promise<File> {
    const imagem = await createImageBitmap(arquivo);
    const escala = Math.min(1, 1920 / Math.max(imagem.width, imagem.height));
    const tela = document.createElement('canvas');
    tela.width = Math.round(imagem.width * escala);
    tela.height = Math.round(imagem.height * escala);
    const pincel = tela.getContext('2d')!;
    // JPEG não tem transparência: sem o fundo branco, ela viraria preto.
    pincel.fillStyle = '#fff';
    pincel.fillRect(0, 0, tela.width, tela.height);
    pincel.drawImage(imagem, 0, 0, tela.width, tela.height);
    for (const qualidade of [0.92, 0.8, 0.65]) {
        const pronto = await new Promise<Blob | null>((ok) => tela.toBlob(ok, 'image/jpeg', qualidade));
        if (pronto && pronto.size <= POR_ARQUIVO) {
            return new File([pronto], arquivo.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' });
        }
    }
    throw new Error('não coube');
}

/** Confere e, se for imagem grande demais, reduz. Devolve o que entrou e o que dizer sobre o que ficou de fora. */
export async function preparar(
    candidatos: File[], jaTem: File[] = [], opcoes: { aceite?: string; maximo?: number } = {},
): Promise<{ aceitos: File[]; recusas: string[] }> {
    const { aceite = TUDO, maximo = Infinity } = opcoes;
    const extensoes = aceite.split(',');
    const aceitos: File[] = [];
    const recusas: string[] = [];
    let soma = jaTem.reduce((n, a) => n + a.size, 0);
    for (let arquivo of candidatos) {
        if (!extensoes.some((x) => arquivo.name.toLowerCase().endsWith(x))) {
            recusas.push(aceite === IMAGENS
                ? `"${arquivo.name}" não é imagem. O resto entra pela tarefa aberta.`
                : `"${arquivo.name}" não é de um tipo aceito.`);
            continue;
        }
        if (jaTem.length + aceitos.length >= maximo) {
            recusas.push(`Até ${maximo} arquivos por vez. "${arquivo.name}" ficou de fora.`);
            continue;
        }
        if (arquivo.size > POR_ARQUIVO) {
            try {
                if (!ehImagem(arquivo)) throw new Error('grande demais');
                arquivo = await reduzir(arquivo);
            } catch {
                recusas.push(`"${arquivo.name}" passa de 12 MB.`);
                continue;
            }
        }
        if (maximo !== Infinity && soma + arquivo.size > POR_ENVIO) {
            recusas.push(`Os arquivos passam de 15 MB juntos. "${arquivo.name}" ficou de fora.`);
            continue;
        }
        soma += arquivo.size;
        aceitos.push(arquivo);
    }
    return { aceitos, recusas };
}

/** Os arquivos da área de transferência. A captura de tela chega sem nome próprio: ganha um. */
export function colados(e: ClipboardEvent): File[] {
    return [...(e.clipboardData?.items ?? [])]
        .filter((i) => i.kind === 'file')
        .map((i) => i.getAsFile())
        .filter((a): a is File => !!a)
        .map((a) => {
            if (a.name && !/^image\.\w+$/i.test(a.name)) return a;
            const agora = new Date();
            const n = (x: number) => String(x).padStart(2, '0');
            const quando = `${agora.getFullYear()}-${n(agora.getMonth() + 1)}-${n(agora.getDate())}-${n(agora.getHours())}${n(agora.getMinutes())}${n(agora.getSeconds())}`;
            return new File([a], `captura-${quando}.${a.type.split('/')[1]?.replace('jpeg', 'jpg') ?? 'png'}`, { type: a.type });
        });
}

/** Separa em envios que cabem no limite do servidor. */
export function emLevas(arquivos: File[]): File[][] {
    const levas: File[][] = [];
    let soma = 0;
    for (const a of arquivos) {
        const atual = levas.at(-1);
        if (atual && atual.length < POR_VEZ && soma + a.size <= POR_ENVIO) {
            atual.push(a);
            soma += a.size;
        } else {
            levas.push([a]);
            soma = a.size;
        }
    }
    return levas;
}
