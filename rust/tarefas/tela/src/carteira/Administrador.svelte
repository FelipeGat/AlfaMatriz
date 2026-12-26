<script lang="ts" module>
    export interface Admin { nome: string; email: string; senha: string }
    export const semAdmin = (): Admin => ({ nome: '', email: '', senha: '' });
</script>

<script lang="ts">
    /** Quem vai entrar pela primeira vez no outro sistema. */
    let { admin = $bindable() }: { admin: Admin } = $props();
    const uid = $props.id();
    const campo = 'block w-full h-9 max-md:h-11 px-2.5 py-0 rounded-control bg-input border-line text-[13.5px] max-md:text-[16px]';
    const rotulo = 'mb-[5px] block text-[12px] font-medium text-ink-dim';
</script>

<div class="grid gap-3 sm:grid-cols-2">
    <div class="sm:col-span-2"><label for="{uid}-nome" class={rotulo}>Nome de quem administra</label><input id="{uid}-nome" type="text" bind:value={admin.nome} required maxlength="100" autocomplete="off" class={campo}></div>
    <div><label for="{uid}-email" class={rotulo}>E-mail para entrar</label><input id="{uid}-email" type="email" bind:value={admin.email} required maxlength="255" autocomplete="off" class={campo}></div>
    <div><label for="{uid}-senha" class={rotulo}>Senha, com 8 caracteres ou mais</label><input id="{uid}-senha" type="password" bind:value={admin.senha} required minlength="8" autocomplete="new-password" class={campo}></div>
</div>
