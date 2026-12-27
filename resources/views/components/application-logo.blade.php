@props(['icone' => 'h-5 w-5', 'wordmark' => 'h-[15px]', 'alt' => 'AlfaMatriz'])

{{--
    A marca é sempre o par ícone + wordmark: o ícone é um M com a matriz no
    centro e sustenta sozinho o menu recolhido e o favicon; o wordmark entra
    quando há largura para ele.

    O ícone fica cerca de um terço MAIOR que o nome (decisão do dono,
    27/12/2026). Nos sistemas irmãos os dois têm a mesma altura, mas lá o ícone
    é figura; aqui ele é um M, e na altura do nome lia-se "M AlfaMatriz".

    O ponto do ícone e a palavra "Matriz" têm sempre a mesma cor, que é o padrão
    da casa, e ela muda com o tema: clara no escuro, escura no claro. Por isso
    são dois arquivos de cada, e quem escolhe é o CSS (`.marca-escuro` /
    `.marca-claro`), porque o tema é classe no <html>, e não o do aparelho.

    O wordmark é desenhado com a Alfa Logo, a letra própria da casa para o nome
    dos sistemas, desde 26/12/2026. É imagem, e não texto: a letra não precisa
    ser baixada, e o PDF dos relatórios usa o mesmo arquivo. O `?v=` muda quando
    o desenho muda, senão o navegador segue mostrando o que já tinha guardado.
--}}
<span {{ $attributes->merge(['class' => 'inline-flex items-center gap-2']) }} role="img" aria-label="{{ $alt }}">
    <img src="/icon-matriz-escuro.svg?v=1" alt="" class="marca-escuro {{ $icone }} shrink-0">
    <img src="/icon-matriz-claro.svg?v=1" alt="" class="marca-claro {{ $icone }} shrink-0">
    <img src="/alfamatriz-escuro.png?v=1" alt="" class="marca-escuro {{ $wordmark }} w-auto shrink-0">
    <img src="/alfamatriz.png?v=2" alt="" class="marca-claro {{ $wordmark }} w-auto shrink-0">
</span>
