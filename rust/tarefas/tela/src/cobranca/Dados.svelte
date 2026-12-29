<script lang="ts">
    import Campo from '../carteira/Campo.svelte';
    import { comoCep, peloCep, peloCnpj } from '../carteira/consultas';
    import Quadro from '../carteira/Quadro.svelte';
    import { comEste, opcoesDe } from '../financeiro/lancamentos.svelte';
    import { comoDocumento } from '../funil/formato';
    import { quadro } from '../quadro.svelte';
    import Selo from '../Selo.svelte';
    import { cobrancas } from './estado.svelte';
    import type { Falta, Revenda } from './tipos';

    let { r }: { r: Revenda } = $props();
    let edita = $derived(quadro.eu.boletos.editar);
    let contas = $derived(cobrancas.dados!.contas);
    let opcoes = $derived(opcoesDe(comEste(contas.filter((c) => c.ativa), contas.find((c) => c.id === r.conta)), 'Escolher'));
    const DIAS = [['', 'Dia 5, o de sempre'] as const, ...Array.from({ length: 28 }, (_, i) => [String(i + 1), `Todo dia ${i + 1}`] as const)];
    const salvar = (corpo: object) => cobrancas.gravar(String(r.id), corpo);
    const texto = (campo: string) => (v: string | null) => salvar({ [campo]: v });
    const numero = (campo: string) => (v: string | null) => salvar({ [campo]: Number(v) || null });
    /** O CEP novo traz a rua junto; o que não vier de lá fica como está. */
    async function mudarCep(v: string | null) { return salvar({ cep: v, ...(v && await peloCep(v)) }); }
    /** O CNPJ preenche só o que está vazio. */
    async function mudarCnpj(v: string | null) {
        const e = v ? await peloCnpj(v) : null;
        const vazios = (['cep', 'logradouro', 'numero', 'bairro', 'cidade', 'uf'] as const).filter((k) => !r[k] && e?.[k]);
        // Endereço pela metade de dois lugares não serve: só entra se não havia nenhum.
        return salvar({ cnpj: v, ...(!r.cep && !r.logradouro ? Object.fromEntries(vazios.map((k) => [k, e![k]])) : {}) });
    }
</script>

{#snippet falta(campo: Falta)}{#if r.por_cliente && r.falta.includes(campo)}<span class="ml-auto shrink-0"><Selo cor="warn">Falta</Selo></span>{/if}{/snippet}

<section aria-label="Dados do boleto" data-dados-do-boleto class="min-w-0">
    <h2 class="text-[14px] font-semibold">Dados do boleto</h2>
    <p class="mb-2 mt-0.5 text-[12.5px] text-ink-mute">São os mesmos do cadastro da revenda.</p>
    <Quadro>
        <Campo rotulo="CNPJ" valor={r.cnpj} mostrar={comoDocumento} arrumar={comoDocumento} salvar={mudarCnpj} {edita} exemplo="00.000.000/0000-00" maximo={20} casas="col-span-6 lg:col-span-2">{@render falta('cnpj')}</Campo>
        <Campo rotulo="E-mail de quem paga" valor={r.email} tipo="email" salvar={texto('email')} {edita} exemplo="financeiro@empresa.com.br" maximo={190} casas="col-span-6 lg:col-span-2">{@render falta('email')}</Campo>
        <Campo rotulo="CEP" valor={r.cep} arrumar={comoCep} salvar={mudarCep} {edita} exemplo="00000-000" maximo={9} casas="col-span-6 lg:col-span-2">{@render falta('cep')}</Campo>
        <Campo rotulo="Rua" valor={r.logradouro} salvar={texto('logradouro')} {edita} maximo={190} casas="col-span-6 lg:col-span-3">{@render falta('logradouro')}</Campo>
        <Campo rotulo="Número" valor={r.numero} salvar={texto('numero')} {edita} maximo={20} casas="col-span-2 lg:col-span-1" />
        <Campo rotulo="Bairro" valor={r.bairro} salvar={texto('bairro')} {edita} maximo={120} casas="col-span-4 lg:col-span-2" />
        <Campo rotulo="Cidade" valor={r.cidade} salvar={texto('cidade')} {edita} maximo={120} casas="col-span-4 lg:col-span-2">{@render falta('cidade')}</Campo>
        <Campo rotulo="UF" valor={r.uf} arrumar={(t) => t.trim().toUpperCase()} salvar={texto('uf')} {edita} exemplo="TO" maximo={2} casas="col-span-2 lg:col-span-1">{@render falta('uf')}</Campo>
        <Campo rotulo="Vencimento" valor={r.dia ? String(r.dia) : null} falado="Dia 5, o de sempre" opcoes={DIAS} salvar={numero('dia')} {edita} casas="col-span-6 sm:col-span-3 lg:col-span-1" />
        <Campo rotulo="Conta em que o dinheiro entra" valor={r.conta ? String(r.conta) : null} {opcoes} salvar={numero('conta')} {edita} casas="col-span-6 sm:col-span-3 lg:col-span-2">{@render falta('conta')}</Campo>
    </Quadro>
</section>
