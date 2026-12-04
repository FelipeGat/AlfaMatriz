{{--
    Quem pediu e o prazo combinado com o cliente (T-715), na tarefa nova.

    Não se exige uma DATA, e sim uma resposta: data obrigatória faz a pessoa
    inventar uma, e tudo vira urgente. Por isso nenhuma das duas opções vem
    marcada. O prazo do time é outro campo, da triagem.

    No bug, quem foi afetado já está no relato, e "Quem pediu" some.

    Espera: $sufixo e o `tipo` e o `combinado` do formulário.
--}}
<div class="pt-4 border-t border-rule-strong flex flex-col gap-3" data-combinado>
    <div x-show="tipo !== 'bug'">
        <label for="pedido_por-{{ $sufixo }}" class="block mb-[5px] text-[12px] font-medium text-ink-dim">Quem pediu</label>
        <input id="pedido_por-{{ $sufixo }}" name="pedido_por" type="text" maxlength="255"
               :required="tipo !== 'bug'" value="{{ old('pedido_por') }}"
               placeholder="Cliente e pessoa, ou “ideia nossa”"
               class="block w-full h-9 px-2.5 py-0 rounded-control bg-input border-line text-ink text-[13.5px]">
    </div>

    <fieldset>
        <legend class="mb-[5px] text-[12px] font-medium text-ink-dim">Prazo combinado com o cliente</legend>
        <div class="flex flex-wrap items-center gap-x-5 gap-y-1 text-[13px] text-ink">
            <label class="flex h-9 items-center gap-2">
                <input type="radio" name="combinado" value="nao" x-model="combinado" required>
                Sem prazo combinado
            </label>
            <label class="flex h-9 items-center gap-2">
                <input type="radio" name="combinado" value="sim" x-model="combinado" required>
                Combinado para
            </label>
            <input type="date" name="combinado_para" aria-label="Data combinada com o cliente"
                   x-show="combinado === 'sim'" x-cloak :required="combinado === 'sim'" value="{{ old('combinado_para') }}"
                   class="-ml-3 h-9 px-2.5 py-0 rounded-control bg-input border-line text-ink text-[13px]">
        </div>
    </fieldset>
</div>
