@props(['value'])

<label {{ $attributes->merge(['class' => 'block font-mono text-[11px] font-medium caixa-frase tracking-caps text-ink-faint']) }}>
    {{ $value ?? $slot }}
</label>
