<?php

return [
    // apiperu.pe: nombres de RENIEC por DNI. La llave vive SOLO aquí (nunca llega a los locales):
    // los programas de los locales preguntan al panel con su clave y el panel pregunta a apiperu.
    // Antes de gastar una consulta se busca en personas_dni (lo ya encontrado) y en el padrón RUC.
    'apiperu' => [
        'token' => env('APIPERU_TOKEN', ''),
        'url' => env('APIPERU_URL', 'https://api.apiperu.pe/dni'),
        // Consultas por mes calendario (plan gratuito: 100). 0 = sin tope.
        'limite_mes' => (int) env('APIPERU_LIMITE_MES', 100),
    ],

    // Otro proveedor de datos de RENIEC para DNI (opcional, de pago: Decolecta, apis.net.pe, etc.).
    // La URL lleva {dni}; el token va como "Authorization: Bearer". Sin esto, el DNI se busca en
    // SUNAT (solo encuentra a quienes tienen RUC).
    'dni_url' => env('CONSULTA_DNI_URL', ''),
    'dni_token' => env('CONSULTA_DNI_TOKEN', ''),

    // Relevo para RUC (provisional, mientras no esté cargado el padrón): el servicio peru-consult-api
    // propio en otro hosting. URL con {ruc} y su token, ej.
    // https://apisunat.perudevsolutions.com/public/api/v1/ruc/{ruc}?token=XXXX
    'ruc_url' => env('CONSULTA_RUC_URL', ''),

    // Token para sistemas propios que no son locales ni empresas (ej. otra web del proveedor).
    'token' => env('CONSULTA_TOKEN', ''),
];
