@props(['icone' => 'h-7 w-7', 'wordmark' => 'h-[15px]', 'somenteIcone' => false])

{{--
    A marca é sempre o par ícone + wordmark: o ícone é a matriz (um nó central
    ligado a quatro periféricos) e sustenta sozinho o menu recolhido e o
    favicon; o wordmark entra quando há largura para ele.

    O wordmark é desenhado com a Alfa Logo, a letra própria da casa para o nome
    dos sistemas, desde 26/12/2026. É imagem, e não texto: a letra não precisa
    ser baixada, e o PDF dos relatórios usa o mesmo arquivo. O `?v=` muda quando
    o desenho muda, senão o navegador segue mostrando o que já tinha guardado.
--}}
<span {{ $attributes->merge(['class' => 'inline-flex items-center gap-2.5']) }}>
    <img src="/icon-matriz-solid.svg" alt="{{ $somenteIcone ? 'AlfaMatriz' : '' }}" class="{{ $icone }} shrink-0">

    @unless ($somenteIcone)
        <img src="/alfamatriz.png?v=2" alt="AlfaMatriz" class="{{ $wordmark }} w-auto shrink-0">
    @endunless
</span>
