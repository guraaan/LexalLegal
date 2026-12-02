<?php
/* ==========================================================================
   Configuración de las innovaciones (WhatsApp, WebAuthn, recordatorios).
   La conexión a MySQL sigue en config.php, sin cambios.
   ========================================================================== */

/* ---------- WebAuthn / Passkeys ----------
   RP_ID: el dominio SIN https ni rutas (ej. "midominio.infinityfreeapp.com").
   Déjalo vacío para usar automáticamente el dominio con el que se abre la página.
   WebAuthn solo funciona con https (o en http://localhost). */
const WEBAUTHN_RP_ID   = '';
const WEBAUTHN_RP_NAME = 'Pagarés Lexa Legal';

/* ---------- WhatsApp ----------
   WA_PROVEEDOR:
     'wame'    -> GRATIS (recomendado). Al pulsar «Enviar» se abre WhatsApp (app o WhatsApp Web)
                  con el mensaje ya escrito y el número del deudor; solo confirmas con «Enviar».
                  No necesita cuentas ni tokens. Los recordatorios programados te avisan
                  (globo rojo del chat) cuando ya toca enviarlos.
     'ninguno' -> no se abre nada; los mensajes se guardan como «Vista previa (no enviado)».
     'meta'    -> WhatsApp Business Platform (envío automático; Meta COBRA por mensaje).
     'twilio'  -> Twilio (sandbox gratuito solo para pruebas; en producción cobra). */
const WA_PROVEEDOR = 'wame';

/* Meta Cloud API (developers.facebook.com → tu app → WhatsApp → Configuración de la API) */
const META_TOKEN            = '';   // token de acceso permanente (usuario del sistema)
const META_PHONE_NUMBER_ID  = '';   // "Identificador del número de teléfono"
const META_API_VERSION      = 'v21.0';
const META_APP_SECRET       = '';   // para validar la firma del webhook (X-Hub-Signature-256)
const META_WEBHOOK_VERIFY   = '';   // texto libre que también escribes en Meta al configurar el webhook

/* Twilio (twilio.com/console) */
const TWILIO_SID   = '';
const TWILIO_TOKEN = '';
const TWILIO_FROM  = 'whatsapp:+14155238886';   // número del sandbox de Twilio

/* Código de país por defecto para números de 10 dígitos (México = 52) */
const WA_LADA_PAIS = '52';

/* Token secreto para ejecutar cron_recordatorios.php desde un cron externo gratuito
   (ej. cron-job.org). CÁMBIALO por una cadena larga y aleatoria. */
const CRON_TOKEN = 'BQ5QfFxN_1Ivysz9T6NniKsUW3DYBJXLu3Zw9hyRvMo';
