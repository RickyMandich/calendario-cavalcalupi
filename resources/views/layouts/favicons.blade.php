{{-- Icone del sito: file generati dal Dockerfile (stage icon-builder) a partire da public/icon.svg,
     consegnati in public/build/icons (serviti da nginx su /build/icons/*). Vedi docker/icons/generate-icons.sh.
     Non si referenzia direttamente l'SVG sorgente: si usano sempre i file generati dal build.
     Icons::url() aggiunge ?v=<versione app> per non restare con le icone vecchie in cache. --}}
<link rel="icon" type="image/png" sizes="32x32" href="{{ \App\Support\Icons::url('favicon-32x32.png') }}">
<link rel="icon" type="image/png" sizes="16x16" href="{{ \App\Support\Icons::url('favicon-16x16.png') }}">
<link rel="shortcut icon" href="{{ \App\Support\Icons::url('favicon.ico') }}">
<link rel="apple-touch-icon" sizes="180x180" href="{{ \App\Support\Icons::url('apple-touch-icon.png') }}">
<link rel="manifest" href="{{ \App\Support\Icons::url('site.webmanifest') }}">
