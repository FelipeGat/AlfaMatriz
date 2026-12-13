<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        // Anexos e prévias da Central de IA. Em produção (azul/verde) a pasta
        // da aplicação troca a cada publicação: o .env aponta este disco para
        // compartilhado/central-ia (deploy/publicar.sh), senão os arquivos
        // sumiriam da vista na troca seguinte.
        'central_ia' => [
            'driver' => 'local',
            'root' => env('CENTRAL_IA_ARQUIVOS_ROOT', storage_path('app/private')),
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        // Mídias do WhatsApp do suporte (Suporte\Midias) e tudo o que for
        // gravado sem nome de disco. Em produção o .env aponta para
        // compartilhado/privado (deploy/publicar.sh): dentro da versão, cada
        // cópia azul/verde guardava a sua metade, e a cada troca metade sumia
        // da vista e dependia de o Gestor ainda ter o arquivo.
        'local' => [
            'driver' => 'local',
            'root' => env('LOCAL_ARQUIVOS_ROOT', storage_path('app/private')),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            // Anexos de cobranças e contas a pagar são dado do usuário, não da
            // versão. Em produção a publicação é azul/verde (deploy/publicar.sh):
            // a pasta da aplicação troca a cada versão, e um anexo gravado
            // dentro dela sumiria da vista na troca seguinte — sem erro nenhum,
            // só um download que passa a responder "arquivo não encontrado".
            // Por isso o servidor aponta esta raiz para compartilhado/anexos.
            'root' => env('FILESYSTEM_PUBLIC_ROOT', storage_path('app/public')),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        // Mesma raiz do disco `public` acima — se as duas divergirem, o
        // `storage:link` de cada publicação aponta para uma pasta e a
        // aplicação grava noutra.
        public_path('storage') => env('FILESYSTEM_PUBLIC_ROOT', storage_path('app/public')),
    ],

];
