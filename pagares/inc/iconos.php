<?php
/* Iconos SVG en línea (trazo de 2px, estilo uniforme). Uso: <?= icono('carpeta') ?> */
function icono(string $n, int $t = 20): string
{
    static $p = [
        'carpeta'   => '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2Z"/>',
        'chat'      => '<path d="M21 12a8 8 0 0 1-11.8 7L4 20l1.1-4.6A8 8 0 1 1 21 12Z"/><path d="M8.5 10.5h7M8.5 13.5h4.5"/>',
        'ajustes'   => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.7 1.7 0 0 0 .3 1.8l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.8-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.8.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.8 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.8l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.8.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.8-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.8V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1Z"/>',
        'escudo'    => '<path d="M12 3 4 6v6c0 5 3.5 8 8 9 4.5-1 8-4 8-9V6Z"/><path d="m9 12 2 2 4-4"/>',
        'casa'      => '<path d="m3 11 9-7 9 7"/><path d="M5 10v10h14V10"/><path d="M10 20v-6h4v6"/>',
        'salir'     => '<path d="M15 4h3a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-3"/><path d="M10 17l-5-5 5-5M5 12h11"/>',
        'usuarios'  => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18 14.5a6.5 6.5 0 0 1 3.5 5.5"/>',
        'documento' => '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9Z"/><path d="M14 3v6h6M8 13h8M8 17h5"/>',
        'dinero'    => '<rect x="2.5" y="6" width="19" height="12" rx="2"/><circle cx="12" cy="12" r="2.5"/><path d="M6 9.5v5M18 9.5v5"/>',
        'reloj'     => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'alerta'    => '<path d="M10.3 3.9 2 18a2 2 0 0 0 1.7 3h16.6a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4M12 17h.01"/>',
        'mas'       => '<path d="M12 5v14M5 12h14"/>',
        'buscar'    => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
        'lapiz'     => '<path d="M4 20h4L19 9l-4-4L4 16Z"/><path d="m13.5 6.5 4 4"/>',
        'basura'    => '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
        'imprimir'  => '<path d="M6 9V3h12v6"/><rect x="3" y="9" width="18" height="8" rx="2"/><path d="M6 14h12v7H6Z"/>',
        'flecha'    => '<path d="M5 12h14M13 6l6 6-6 6"/>',
        'atras'     => '<path d="M19 12H5M11 6l-6 6 6 6"/>',
        'mic'       => '<rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5 11a7 7 0 0 0 14 0M12 18v3"/>',
        'ubicacion' => '<path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11Z"/><circle cx="12" cy="10" r="2.5"/>',
        'telefono'  => '<path d="M5 3h4l2 5-2.5 1.5a11 11 0 0 0 6 6L16 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 5a2 2 0 0 1 2-2Z"/>',
        'calendario'=> '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'expandir'  => '<path d="M15 3h6v6M9 21H3v-6M21 3l-7 7M3 21l7-7"/>',
        'cerrar'    => '<path d="M18 6 6 18M6 6l12 12"/>',
        'enviar'    => '<path d="M4 12 20 4l-4 16-4-7Z"/><path d="m12 13 8-9"/>',
        'campana'   => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.9 1.9 0 0 0 3.4 0"/>',
        'menu'      => '<path d="M4 6h16M4 12h16M4 18h16"/>',
    ];
    $c = $p[$n] ?? '';
    return '<svg class="ico" viewBox="0 0 24 24" width="' . $t . '" height="' . $t . '" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $c . '</svg>';
}

/** Iniciales para avatares: «Roberto Martínez García» → «RM» */
function iniciales(string $nombre): string
{
    $partes = preg_split('/\s+/', trim(preg_replace('/^(lic|licda|dr|dra|ing)\.?\s+/i', '', $nombre)));
    $i = mb_substr($partes[0] ?? '', 0, 1) . mb_substr($partes[1] ?? '', 0, 1);
    return mb_strtoupper($i ?: '?');
}

/** Ícono oficial de WhatsApp (relleno). */
function iconoWhatsApp(int $t = 24): string
{
    return '<svg viewBox="0 0 24 24" width="' . $t . '" height="' . $t . '" fill="currentColor" aria-hidden="true" focusable="false"><path d="M12 2C6.48 2 2 6.48 2 12c0 1.85.5 3.58 1.37 5.07L2 22l5.11-1.34A9.94 9.94 0 0 0 12 22c5.52 0 10-4.48 10-10S17.52 2 12 2Zm5.07 13.41c-.22.61-1.28 1.16-1.76 1.23-.45.07-1.02.1-1.64-.1a14.9 14.9 0 0 1-1.49-.55C9.8 15.1 8.38 13.2 8.27 13.06c-.11-.14-.9-1.2-.9-2.29 0-1.09.57-1.62.77-1.84.2-.22.44-.27.59-.27l.42.01c.14 0 .32-.05.5.38.19.44.63 1.53.69 1.64.06.11.1.24.02.38-.08.14-.12.23-.24.35-.12.12-.25.27-.36.36-.12.1-.24.2-.1.4.14.2.61.9 1.31 1.46.9.75 1.66.98 1.9 1.09.23.11.37.09.5-.05.14-.14.58-.68.74-.91.16-.23.31-.19.52-.11.21.08 1.32.62 1.55.74.23.11.38.17.44.27.06.1.06.56-.16 1.1Z"/></svg>';
}

/** «Lic. Manuel Varillas Ortega» → «Manuel» */
function primerNombre(string $nombre): string
{
    $sin = trim(preg_replace('/^(lic|licda|dr|dra|ing|mtro|mtra)\.?\s+/i', '', trim($nombre)));
    return explode(' ', $sin)[0] ?: $nombre;
}
