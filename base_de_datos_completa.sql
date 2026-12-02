-- =====================================================================
--  Pagarés Lexa Legal · Base de datos integrada
--  Incluye las tablas originales de AbogadosManu + las tres innovaciones:
--    1) Autenticación WebAuthn / Passkeys / llaves FIDO2
--    2) Chatbot de recordatorios por WhatsApp
--    3) Asistente de voz (historial de dictados SOLO con consentimiento)
--  Se puede importar sobre una base existente: todo usa IF NOT EXISTS
--  y no borra datos. Probado en MySQL 5.7+ / MariaDB 10.3+.
-- =====================================================================
SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- Tablas originales (sin cambios de columnas)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS expedientes (
  id                INT AUTO_INCREMENT PRIMARY KEY,
  codigo_expediente VARCHAR(60) NOT NULL UNIQUE,
  fecha_creacion    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS clientes_deudores (
  id                INT AUTO_INCREMENT PRIMARY KEY,
  id_expediente     INT NOT NULL,
  nombre_completo   VARCHAR(150) NOT NULL,
  domicilio         VARCHAR(255) NOT NULL,
  poblacion         VARCHAR(120) NOT NULL,
  telefono          VARCHAR(30) DEFAULT NULL,
  monto_total_deuda DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  fecha_registro    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_cli_exp FOREIGN KEY (id_expediente) REFERENCES expedientes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pagares (
  id                INT AUTO_INCREMENT PRIMARY KEY,
  id_cliente        INT NOT NULL,
  numero_pagare     INT NOT NULL,
  total_pagares     INT NOT NULL,
  bueno_por         DECIMAL(12,2) NOT NULL,
  lugar_expedicion  VARCHAR(150) NOT NULL,
  dia_expedicion    INT NOT NULL,
  mes_expedicion    VARCHAR(20) NOT NULL,
  ano_expedicion    INT NOT NULL,
  fecha_vencimiento DATE NOT NULL,
  estatus           ENUM('vigente','pagado','cancelado','dacion') NOT NULL DEFAULT 'vigente',  -- cambia solo con llave
  interes_condonado TINYINT(1) NOT NULL DEFAULT 0,
  nota_estatus      VARCHAR(255) DEFAULT NULL,
  fecha_estatus     DATETIME DEFAULT NULL,
  CONSTRAINT fk_pag_cli FOREIGN KEY (id_cliente) REFERENCES clientes_deudores(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS configuracion (
  clave VARCHAR(60) PRIMARY KEY,
  valor TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Usuarios y sesión (compartidos por las tres innovaciones)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS usuarios (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  nombre          VARCHAR(150) NOT NULL,
  correo          VARCHAR(150) NOT NULL UNIQUE,
  contrasena_hash VARCHAR(255) NOT NULL,          -- password_hash(); nunca texto plano
  rol             ENUM('admin','abogado') NOT NULL DEFAULT 'abogado',
  activo          TINYINT(1) NOT NULL DEFAULT 1,
  webauthn_handle VARBINARY(32) NOT NULL UNIQUE,   -- identificador opaco para WebAuthn (no es el id ni el correo)
  guardar_dictados TINYINT(1) NOT NULL DEFAULT 0,  -- consentimiento para guardar transcripciones
  creado          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ultimo_acceso   DATETIME DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Innovación 2 · Credenciales WebAuthn (passkeys, huella, rostro, YubiKey)
-- Solo se guarda la CLAVE PÚBLICA. La biometría nunca sale del dispositivo.
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS credenciales_webauthn (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  id_usuario     INT NOT NULL,
  nombre         VARCHAR(80) NOT NULL,             -- etiqueta que pone el usuario: "Mi celular", "YubiKey azul"
  credential_id  VARCHAR(512) NOT NULL UNIQUE,     -- base64url
  clave_publica  TEXT NOT NULL,                    -- PEM
  alg            INT NOT NULL,                     -- -7 ES256 · -257 RS256
  contador       BIGINT UNSIGNED NOT NULL DEFAULT 0,
  transportes    VARCHAR(100) DEFAULT NULL,        -- usb,nfc,ble,hybrid,internal
  aaguid         CHAR(36) DEFAULT NULL,
  estado         ENUM('pendiente','activa','revocada') NOT NULL DEFAULT 'pendiente',  -- el administrador activa o revoca
  revisada_por   INT DEFAULT NULL,
  revisada_en    DATETIME DEFAULT NULL,
  creado         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ultimo_uso     DATETIME DEFAULT NULL,
  CONSTRAINT fk_cred_usr FOREIGN KEY (id_usuario) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Bitácora de auditoría: cada acción crítica autorizada (o intentada) con la llave
CREATE TABLE IF NOT EXISTS bitacora_auditoria (
  id                INT AUTO_INCREMENT PRIMARY KEY,
  id_usuario        INT DEFAULT NULL,
  accion            VARCHAR(30) NOT NULL,              -- liquidar, reabrir, cancelar, condonar, dacion, activar_llave, revocar_llave
  id_cliente        INT DEFAULT NULL,
  numero_pagare     INT DEFAULT NULL,
  detalle           VARCHAR(255) DEFAULT NULL,
  id_credencial     INT DEFAULT NULL,
  credencial_nombre VARCHAR(80) DEFAULT NULL,
  ip                VARCHAR(45) DEFAULT NULL,
  navegador         VARCHAR(160) DEFAULT NULL,
  resultado         ENUM('exitoso','fallido','cancelado','denegado') NOT NULL,
  creado            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_bit_fecha (creado),
  INDEX idx_bit_cliente (id_cliente),
  CONSTRAINT fk_bit_usr  FOREIGN KEY (id_usuario) REFERENCES usuarios(id) ON DELETE SET NULL,
  CONSTRAINT fk_bit_cred FOREIGN KEY (id_credencial) REFERENCES credenciales_webauthn(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS accesos (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  id_usuario INT DEFAULT NULL,
  correo     VARCHAR(150) DEFAULT NULL,
  metodo     ENUM('contrasena','webauthn') NOT NULL,
  exito      TINYINT(1) NOT NULL,
  ip         VARCHAR(45) DEFAULT NULL,
  fecha      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_acc_fecha (ip, fecha),
  CONSTRAINT fk_acc_usr FOREIGN KEY (id_usuario) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Innovación 1 · Chatbot de WhatsApp
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS plantillas_mensaje (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  codigo          VARCHAR(30) NOT NULL UNIQUE,
  titulo          VARCHAR(100) NOT NULL,
  categoria       ENUM('preventivo','vencimiento','cobranza','pago','administrativo','cita','documentos') NOT NULL,
  contenido       TEXT NOT NULL,                   -- con variables {nombre} {monto} {fecha} ...
  meta_nombre     VARCHAR(120) DEFAULT NULL,       -- nombre de la plantilla APROBADA en Meta (opcional)
  meta_idioma     VARCHAR(10)  DEFAULT 'es_MX',
  meta_parametros VARCHAR(255) DEFAULT NULL,       -- variables en orden para {{1}},{{2}}…  ej: nombre,numero_pagare,monto,fecha
  activa          TINYINT(1) NOT NULL DEFAULT 1,
  actualizado     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS conversaciones (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  id_cliente     INT NOT NULL UNIQUE,              -- una conversación por deudor
  telefono       VARCHAR(20) NOT NULL,             -- E.164 sin "+": 5212221234567
  tel_verificado TINYINT(1) NOT NULL DEFAULT 0,    -- el abogado confirmó que el número es correcto
  verificado_por INT DEFAULT NULL,
  verificado_en  DATETIME DEFAULT NULL,
  ultimo_entrante DATETIME DEFAULT NULL,           -- último mensaje recibido (abre la ventana de 24 h)
  creada         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizada    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_conv_cli FOREIGN KEY (id_cliente) REFERENCES clientes_deudores(id) ON DELETE CASCADE,
  CONSTRAINT fk_conv_ver FOREIGN KEY (verificado_por) REFERENCES usuarios(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mensajes (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  id_conversacion INT NOT NULL,
  id_usuario      INT DEFAULT NULL,                -- quién lo preparó (NULL = automático / entrante)
  direccion       ENUM('saliente','entrante') NOT NULL DEFAULT 'saliente',
  telefono        VARCHAR(20) NOT NULL,            -- número del destinatario en el momento del envío
  contenido       TEXT NOT NULL,
  tipo            ENUM('predeterminado','personalizado','recordatorio','entrante') NOT NULL,
  id_plantilla    INT DEFAULT NULL,
  estado          ENUM('vista_previa','abierto','pendiente','enviado','entregado','leido','error') NOT NULL DEFAULT 'pendiente',
  proveedor       ENUM('ninguno','wame','meta','twilio') NOT NULL DEFAULT 'ninguno',
  id_externo      VARCHAR(128) DEFAULT NULL,       -- wamid de Meta / SID de Twilio
  error_detalle   VARCHAR(500) DEFAULT NULL,
  creado          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  actualizado     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_msg_conv (id_conversacion, creado),
  INDEX idx_msg_ext (id_externo),
  CONSTRAINT fk_msg_conv FOREIGN KEY (id_conversacion) REFERENCES conversaciones(id) ON DELETE CASCADE,
  CONSTRAINT fk_msg_usr  FOREIGN KEY (id_usuario) REFERENCES usuarios(id) ON DELETE SET NULL,
  CONSTRAINT fk_msg_pla  FOREIGN KEY (id_plantilla) REFERENCES plantillas_mensaje(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS recordatorios (
  id              INT AUTO_INCREMENT PRIMARY KEY,
  id_conversacion INT NOT NULL,
  id_usuario      INT DEFAULT NULL,
  contenido       TEXT NOT NULL,
  tipo            ENUM('predeterminado','personalizado') NOT NULL,
  id_plantilla    INT DEFAULT NULL,
  programado_para DATETIME NOT NULL,
  estado          ENUM('programado','procesado','cancelado') NOT NULL DEFAULT 'programado',
  id_mensaje      INT DEFAULT NULL,                -- mensaje generado al procesarse
  creado          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_rec_pend (estado, programado_para),
  CONSTRAINT fk_rec_conv FOREIGN KEY (id_conversacion) REFERENCES conversaciones(id) ON DELETE CASCADE,
  CONSTRAINT fk_rec_usr  FOREIGN KEY (id_usuario) REFERENCES usuarios(id) ON DELETE SET NULL,
  CONSTRAINT fk_rec_pla  FOREIGN KEY (id_plantilla) REFERENCES plantillas_mensaje(id) ON DELETE SET NULL,
  CONSTRAINT fk_rec_msg  FOREIGN KEY (id_mensaje) REFERENCES mensajes(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Innovación 3 · Historial de dictados (solo si usuarios.guardar_dictados = 1)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS transcripciones (
  id         INT AUTO_INCREMENT PRIMARY KEY,
  id_usuario INT NOT NULL,
  contexto   VARCHAR(40) NOT NULL,                 -- 'mensaje', 'recordatorio', ...
  texto      TEXT NOT NULL,
  creado     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_tra_usr FOREIGN KEY (id_usuario) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Notificaciones (campana + push del celular/computadora)
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS notificaciones (
  id           INT AUTO_INCREMENT PRIMARY KEY,
  id_usuario   INT NOT NULL,
  tipo         ENUM('vence_pronto','vence_hoy','vencido','recordatorio','sistema') NOT NULL,
  titulo       VARCHAR(150) NOT NULL,
  cuerpo       VARCHAR(300) NOT NULL,
  url          VARCHAR(255) NOT NULL DEFAULT 'index.php',
  clave        VARCHAR(120) NOT NULL,              -- evita repetir el mismo aviso
  leida        TINYINT(1) NOT NULL DEFAULT 0,
  enviada_push TINYINT(1) NOT NULL DEFAULT 0,
  creado       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_notif (id_usuario, clave),
  INDEX idx_notif_usr (id_usuario, leida, id),
  CONSTRAINT fk_notif_usr FOREIGN KEY (id_usuario) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS suscripciones_push (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  id_usuario    INT NOT NULL,
  endpoint      TEXT NOT NULL,                      -- dirección del servicio push del navegador
  endpoint_hash CHAR(64) NOT NULL UNIQUE,
  token         CHAR(64) NOT NULL UNIQUE,           -- con él el service worker pide el texto del aviso
  ultimo_id     INT NOT NULL DEFAULT 0,
  navegador     VARCHAR(120) DEFAULT NULL,
  creado        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_push_usr FOREIGN KEY (id_usuario) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ---------------------------------------------------------------------
-- Plantillas predeterminadas (tomadas del proyecto del chatbot y ampliadas)
-- ---------------------------------------------------------------------
INSERT IGNORE INTO plantillas_mensaje (codigo, titulo, categoria, contenido) VALUES
('AVISO_ANTICIPADO','Aviso anticipado','preventivo',
 'Estimado/a {nombre}, le recordamos que su pagaré #{numero_pagare} de {total_pagares} por {monto} vence el {fecha}. Puede programar su pago con tiempo. {despacho}'),
('RECORDATORIO_3D','Recordatorio a 3 días','vencimiento',
 'Recordatorio de pago: {nombre}, su pagaré #{numero_pagare} de {total_pagares} por {monto} vence el {fecha}. Le agradecemos realizar su pago a tiempo. {despacho}'),
('VENCE_HOY','Vence hoy','vencimiento',
 '{nombre}, hoy {fecha} vence su pagaré #{numero_pagare} de {total_pagares} por {monto}. Si ya pagó, envíenos su comprobante por este medio. {despacho}'),
('VENCIDO','Pagaré vencido','cobranza',
 'Estimado/a {nombre}, no hemos recibido el pago de su pagaré #{numero_pagare} por {monto}, vencido el {fecha}. Le pedimos comunicarse con nosotros para regularizarlo. {despacho}'),
('PAGO_RECIBIDO','Confirmación de pago','pago',
 'Gracias, {nombre}. Confirmamos la recepción de su pago del pagaré #{numero_pagare} por {monto}. {despacho}'),
('CONVENIO','Propuesta de convenio','cobranza',
 'Estimado/a {nombre}, con gusto podemos revisar un convenio de pago para su pagaré #{numero_pagare} por {monto}. Indíquenos qué monto y fecha le resultan viables. {despacho}'),
('CITA','Recordatorio de cita','cita',
 'Hola {nombre}, le recordamos su cita en nuestro despacho el día ____ a las ____ h. Si no puede asistir, avísenos por este medio. {despacho}'),
('DOCUMENTOS','Documentación pendiente','documentos',
 'Hola {nombre}, para continuar con su trámite necesitamos: identificación oficial y comprobante de domicilio. Puede traerlos al despacho o enviarlos por este chat. {despacho}'),
('ACTUALIZA_DATOS','Actualizar datos','administrativo',
 'Hola {nombre}, estamos actualizando nuestros registros. ¿Podría confirmarnos su domicilio y teléfono vigentes? {despacho}');

INSERT IGNORE INTO configuracion (clave, valor) VALUES ('despacho_firma', 'Lexa Legal');

-- =====================================================================
--  DATOS DE EJEMPLO (puedes borrarlos). Contraseña de los 3 usuarios: Demo12345!
--  CÁMBIALA al entrar (Seguridad → Cambiar mi contraseña).
-- =====================================================================
SET FOREIGN_KEY_CHECKS = 0;
INSERT IGNORE INTO configuracion (clave, valor) VALUES ('beneficiario','Lic. Manuel Varillas Ortega'),('lugar_defecto','Puebla, Pue.'),('interes_moratorio','3.5');
UPDATE configuracion SET valor='Lexa Legal · Puebla, Pue. · 222 157 0081' WHERE clave='despacho_firma';
INSERT IGNORE INTO usuarios (id,nombre,correo,contrasena_hash,rol,activo,webauthn_handle) VALUES
(1,'Lic. Manuel Varillas Ortega','admin@lexalegal.mx','$2y$10$dFQM26oOgv4NAGVC9rVQY.MEhm7uEtPfk.bFjArHOwg/qvDcMyiuS','admin',1,UNHEX('1c8e51db3c64db38fb9d81792595393c2d4916ac25601fc21b94a1599e47ef46')),
(2,'Lic. Juan Pérez Morales','juan@lexalegal.mx','$2y$10$dFQM26oOgv4NAGVC9rVQY.MEhm7uEtPfk.bFjArHOwg/qvDcMyiuS','abogado',1,UNHEX('e399d33e8c95531a667359a642540afdd7077c294889aa699a0cd17a83b8a755')),
(3,'Lic. Carla López Ríos','carla@lexalegal.mx','$2y$10$dFQM26oOgv4NAGVC9rVQY.MEhm7uEtPfk.bFjArHOwg/qvDcMyiuS','abogado',1,UNHEX('b956714cfd8e4494797d738643bd02ee7a48b53f5aee2883211351f8a8da2bde'));
INSERT IGNORE INTO expedientes (id,codigo_expediente,fecha_creacion) VALUES
(1,'EXP-2026-001','2026-01-10 09:00:00'),(2,'EXP-2026-002','2026-02-15 10:30:00'),(3,'EXP-2026-003','2026-03-20 11:00:00');
INSERT IGNORE INTO clientes_deudores (id,id_expediente,nombre_completo,domicilio,poblacion,telefono,monto_total_deuda) VALUES
(1,1,'Roberto Martínez García','Av. Reforma 1234, Col. Centro','Puebla, Pue.','222 123 4567',45000.00),
(2,1,'María Elena Torres Vega','Calle 5 de Mayo 567, Col. Analco','Puebla, Pue.','222 987 6543',28500.00),
(3,2,'Jorge Luis Sánchez Reyes','Blvd. Atlixco 890, Col. La Paz','Puebla, Pue.','222 555 1234',62000.00),
(4,3,'Ana Patricia Gómez Ruiz','Calle Hidalgo 321, Col. Xonaca','San Andrés Cholula, Pue.','222 777 8899',15000.00),
(5,3,'Luis Fernando Díaz Mora','Av. Juárez 456, Col. El Carmen','Cholula, Pue.',NULL,33000.00);
INSERT IGNORE INTO pagares (id,id_cliente,numero_pagare,total_pagares,bueno_por,lugar_expedicion,dia_expedicion,mes_expedicion,ano_expedicion,fecha_vencimiento) VALUES
(1,1,1,3,15000.00,'Puebla, Pue.',10,'Enero',2026,'2026-04-10'),(2,1,2,3,15000.00,'Puebla, Pue.',10,'Enero',2026,'2026-07-10'),(3,1,3,3,15000.00,'Puebla, Pue.',10,'Enero',2026,DATE_ADD(CURDATE(),INTERVAL 5 DAY)),
(4,2,1,2,14250.00,'Puebla, Pue.',15,'Febrero',2026,DATE_SUB(CURDATE(),INTERVAL 10 DAY)),(5,2,2,2,14250.00,'Puebla, Pue.',15,'Febrero',2026,DATE_ADD(CURDATE(),INTERVAL 20 DAY)),
(6,3,1,4,15500.00,'Puebla, Pue.',20,'Marzo',2026,'2026-05-20'),(7,3,2,4,15500.00,'Puebla, Pue.',20,'Marzo',2026,DATE_SUB(CURDATE(),INTERVAL 5 DAY)),(8,3,3,4,15500.00,'Puebla, Pue.',20,'Marzo',2026,DATE_ADD(CURDATE(),INTERVAL 30 DAY)),(9,3,4,4,15500.00,'Puebla, Pue.',20,'Marzo',2026,DATE_ADD(CURDATE(),INTERVAL 60 DAY)),
(10,4,1,2,7500.00,'Puebla, Pue.',1,'Abril',2026,DATE_ADD(CURDATE(),INTERVAL 3 DAY)),(11,4,2,2,7500.00,'Puebla, Pue.',1,'Abril',2026,DATE_ADD(CURDATE(),INTERVAL 33 DAY)),
(12,5,1,3,11000.00,'Cholula, Pue.',5,'Mayo',2026,DATE_SUB(CURDATE(),INTERVAL 2 DAY)),(13,5,2,3,11000.00,'Cholula, Pue.',5,'Mayo',2026,DATE_ADD(CURDATE(),INTERVAL 28 DAY)),(14,5,3,3,11000.00,'Cholula, Pue.',5,'Mayo',2026,DATE_ADD(CURDATE(),INTERVAL 58 DAY));
INSERT IGNORE INTO conversaciones (id,id_cliente,telefono,tel_verificado,verificado_por,verificado_en,ultimo_entrante) VALUES
(1,1,'522221234567',1,2,NOW()-INTERVAL 20 DAY,NOW()-INTERVAL 3 HOUR),(2,2,'522229876543',1,2,NOW()-INTERVAL 15 DAY,NULL),
(3,3,'522225551234',1,3,NOW()-INTERVAL 10 DAY,NOW()-INTERVAL 2 DAY),(4,4,'522227778899',0,NULL,NULL,NULL);
-- 10 mensajes de WhatsApp de ejemplo (los wamid.DEMO son ficticios)
INSERT IGNORE INTO mensajes (id,id_conversacion,id_usuario,direccion,telefono,contenido,tipo,id_plantilla,estado,proveedor,id_externo,error_detalle,creado) VALUES
(1,1,2,'saliente','522221234567','Estimado/a Roberto Martínez García, le recordamos que su pagaré #3 de 3 por $15,000.00 vence pronto. Puede programar su pago con tiempo. Lexa Legal','predeterminado',(SELECT id FROM plantillas_mensaje WHERE codigo='AVISO_ANTICIPADO'),'leido','meta','wamid.DEMO01',NULL,NOW()-INTERVAL 11520 MINUTE),
(2,1,NULL,'entrante','522221234567','Gracias, licenciado. ¿Puedo pagar por transferencia?','entrante',NULL,'entregado','meta','wamid.DEMO02',NULL,NOW()-INTERVAL 10080 MINUTE),
(3,1,2,'saliente','522221234567','Claro, Roberto. Le envío la CLABE por este medio; al pagar mándenos su comprobante. Lexa Legal','personalizado',NULL,'entregado','meta','wamid.DEMO03',NULL,NOW()-INTERVAL 10080 MINUTE),
(4,1,NULL,'entrante','522221234567','Listo, ya transferí. Les mando la foto del comprobante.','entrante',NULL,'entregado','meta','wamid.DEMO04',NULL,NOW()-INTERVAL 180 MINUTE),
(5,2,2,'saliente','522229876543','Estimado/a María Elena Torres Vega, no hemos recibido el pago de su pagaré #1 por $14,250.00. Le pedimos comunicarse con nosotros para regularizarlo. Lexa Legal','predeterminado',(SELECT id FROM plantillas_mensaje WHERE codigo='VENCIDO'),'entregado','meta','wamid.DEMO05',NULL,NOW()-INTERVAL 12960 MINUTE),
(6,2,2,'saliente','522229876543','Estimado/a María Elena, con gusto podemos revisar un convenio de pago. Indíquenos qué monto y fecha le resultan viables. Lexa Legal','predeterminado',(SELECT id FROM plantillas_mensaje WHERE codigo='CONVENIO'),'error','meta','wamid.DEMO06','Meta: Message undeliverable',NOW()-INTERVAL 7200 MINUTE),
(7,3,3,'saliente','522225551234','Hola Jorge Luis, le recordamos su cita en nuestro despacho el viernes a las 10:00 h. Si no puede asistir, avísenos por este medio. Lexa Legal','personalizado',(SELECT id FROM plantillas_mensaje WHERE codigo='CITA'),'leido','meta','wamid.DEMO07',NULL,NOW()-INTERVAL 4320 MINUTE),
(8,3,NULL,'entrante','522225551234','Ahí estaré, gracias.','entrante',NULL,'entregado','meta','wamid.DEMO08',NULL,NOW()-INTERVAL 2880 MINUTE),
(9,3,3,'saliente','522225551234','Hola Jorge Luis, para continuar necesitamos su identificación oficial y comprobante de domicilio. Lexa Legal','predeterminado',(SELECT id FROM plantillas_mensaje WHERE codigo='DOCUMENTOS'),'enviado','meta','wamid.DEMO09',NULL,NOW()-INTERVAL 1440 MINUTE),
(10,4,3,'saliente','522227778899','Ana Patricia, su pagaré #1 de 2 por $7,500.00 vence en 3 días. Le agradecemos realizar su pago a tiempo. Lexa Legal','recordatorio',(SELECT id FROM plantillas_mensaje WHERE codigo='RECORDATORIO_3D'),'vista_previa','ninguno',NULL,'No hay un proveedor de WhatsApp configurado: el mensaje se guardó como vista previa y NO se envió.',NOW()-INTERVAL 720 MINUTE);
INSERT IGNORE INTO recordatorios (id,id_conversacion,id_usuario,contenido,tipo,id_plantilla,programado_para,estado,id_mensaje) VALUES
(1,4,3,'Ana Patricia, su pagaré #1 de 2 por $7,500.00 vence en 3 días. Le agradecemos realizar su pago a tiempo. Lexa Legal','predeterminado',(SELECT id FROM plantillas_mensaje WHERE codigo='RECORDATORIO_3D'),NOW()-INTERVAL 12 HOUR,'procesado',10),
(2,1,2,'Roberto, hoy vence su pagaré #3 de 3 por $15,000.00. Si ya pagó, envíenos su comprobante. Lexa Legal','predeterminado',(SELECT id FROM plantillas_mensaje WHERE codigo='VENCE_HOY'),DATE_ADD(CURDATE(),INTERVAL 5 DAY) + INTERVAL 9 HOUR,'programado',NULL),
(3,3,3,'Jorge Luis, le recordamos su cita de mañana a las 10:00 h. Lexa Legal','personalizado',(SELECT id FROM plantillas_mensaje WHERE codigo='CITA'),NOW()+INTERVAL 2 DAY,'programado',NULL);
-- 10 credenciales de llave/passkey de EJEMPLO: son solo registros de muestra (su clave privada no existe),
-- así que NO sirven para entrar. Las reales se registran desde la pantalla Seguridad. Bórralas con:
--   DELETE FROM credenciales_webauthn WHERE credential_id LIKE 'DEMO-%';
INSERT IGNORE INTO credenciales_webauthn (id,id_usuario,nombre,credential_id,clave_publica,alg,contador,transportes,aaguid,creado,ultimo_uso) VALUES
(1,1,'Huella · Laptop del despacho','DEMO-ORw83MGK_qcTcWyYYvW54K6gW8MPe3uOkKve8O7RIfA','-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE1OXyJidJ3WRIezoHj90un5QZ9zk8
e7Iqh0JmBENtybhg3No+8pi8K0AE83Ni2lgh7Qyvi5XwiUJFpFx3Ah1n+Q==
-----END PUBLIC KEY-----
',-7,7,'internal','00000000-0000-0000-0000-000000000000',NOW()-INTERVAL 29 DAY,NOW()-INTERVAL 3 HOUR),
(2,1,'YubiKey 5 NFC azul','DEMO-VT6N_ZZsU3Y5Slvc3FJjXbV2OK2uifIcop2DE-oZiFM','-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEegXxkbF29gwwxEV0MLhaxjv4AZZ6
r+Da6ipGbh4j/N4hXndk4JpOTM75wK68F7XYTgABzQqxGqgnllUUU9nHsw==
-----END PUBLIC KEY-----
',-7,14,'usb,nfc','00000000-0000-0000-0000-000000000000',NOW()-INTERVAL 28 DAY,NOW()-INTERVAL 6 HOUR),
(3,1,'iPhone de Manuel (Face ID)','DEMO-GvIsI_w1_pvi-NblBjsexgsIBJUy5xzKIowWAi-OGsk','-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE2zaviVe7kWRjYRXYAQUBJWRjRplz
UJJ+eqXSxozEY8/EE0snKN+qEsH9+nZPcdQ+YJl5CpDHwCrQ0Do1Y7SlFQ==
-----END PUBLIC KEY-----
',-7,21,'hybrid,internal','00000000-0000-0000-0000-000000000000',NOW()-INTERVAL 27 DAY,NOW()-INTERVAL 9 HOUR),
(4,2,'Huella · Celular Android','DEMO-NXBg66Os4tvzxhK5PRZiH1s8FVjNTXlsrD0rd36Rl2E','-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEhnqX6sWUq6dYL4FmCinq+CuKbBtZ
uFze7oZdPQ6bWhwf9dHxIn3VRXSLjDDrBRcwdjUylPXYt5vB1IjCOrJcFQ==
-----END PUBLIC KEY-----
',-7,28,'hybrid,internal','00000000-0000-0000-0000-000000000000',NOW()-INTERVAL 26 DAY,NULL),
(5,2,'YubiKey 5C','DEMO-9uN-KJwupwseYySivuXmE0ZflFD5beC0mNt55B_hUuI','-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEsWTiXx+9GfWMhIWQUc/OSNF0IBPM
DUnYn1FOGjh6+SPl88zelp8DchvLagP+xFC0mfjzpu4ueka+n5ITdhtXKA==
-----END PUBLIC KEY-----
',-7,35,'usb','00000000-0000-0000-0000-000000000000',NOW()-INTERVAL 25 DAY,NOW()-INTERVAL 15 HOUR),
(6,2,'Windows Hello · PC escritorio','DEMO-NCjmJUQHPUgU2UpLOalifC4rttzUoLF25RkdT02f2So','-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE/+dYewCr32IjAhuMn1Ri/e7Ib9lB
DeqMqJkPN0p5DXohA2QYvLj5qzESDxZmK+A+xmuhY6Q2kdX8WB/8jya6dA==
-----END PUBLIC KEY-----
',-7,42,'internal','00000000-0000-0000-0000-000000000000',NOW()-INTERVAL 24 DAY,NOW()-INTERVAL 18 HOUR),
(7,3,'Face ID · iPad','DEMO-Pwgdc18zrLTctvzZyvR5Du6EIxpiO_5t_i8rVFoJ4IM','-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEgOQUW0Qyhxv0zPsDhPQTA6cBwYxa
LQ+OUtv4iCLui6eFGsSXz4H2px8Y88B5yOcgQzb9i01z0TgyL05VEDu43Q==
-----END PUBLIC KEY-----
',-7,49,'internal','00000000-0000-0000-0000-000000000000',NOW()-INTERVAL 23 DAY,NOW()-INTERVAL 21 HOUR),
(8,3,'Llave Feitian ePass','DEMO-vWkManIuqxDcsnLcJ8C-SbHqLiQxTT_FaAT4wFnMKts','-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEIsemKDUPHVMvOlQuuBMp7uOkDW5H
YzS6afbDeYq2ytAsYcZcGn+fvy2lkmg7R1jd23Q1mm78PGhwETiJRiYXTg==
-----END PUBLIC KEY-----
',-7,56,'usb,nfc','00000000-0000-0000-0000-000000000000',NOW()-INTERVAL 22 DAY,NULL),
(9,3,'Huella · MacBook','DEMO-0o0Hyb-GsUVVsdbkSV1VMz2-MUBAks7rv9Qwn9zbShs','-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEDK46SkRVvVMMz9ifVvR741qKWTv0
F9rJoHXcUbisy+PxHepAFf3fOsWZdNLZlI7CcbGEIKjqAEgMbbkZdI5lKQ==
-----END PUBLIC KEY-----
',-7,63,'internal','00000000-0000-0000-0000-000000000000',NOW()-INTERVAL 21 DAY,NOW()-INTERVAL 27 HOUR),
(10,3,'Passkey en Google Password Manager','DEMO-ND7v0-zNNvwIKmhg0FZtxkKzI9a2Squu4xF8Kmsqw2s','-----BEGIN PUBLIC KEY-----
MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE2IFTRUCgCIMIRafXpml9n6Dif4Se
9MXsRRrKdqixc5gLDgQTmilaK4FfVn4rDGaVmKz1Z3SSzdgNcecLN/w/Aw==
-----END PUBLIC KEY-----
',-7,70,'hybrid,internal','00000000-0000-0000-0000-000000000000',NOW()-INTERVAL 20 DAY,NOW()-INTERVAL 30 HOUR);
INSERT IGNORE INTO accesos (id,id_usuario,correo,metodo,exito,ip,fecha) VALUES
(1,1,NULL,'webauthn',1,'189.203.10.5',NOW()-INTERVAL 3 HOUR),(2,2,NULL,'webauthn',1,'189.203.10.8',NOW()-INTERVAL 5 HOUR),
(3,NULL,'juan@lexalegal.mx','contrasena',0,'189.203.10.8',NOW()-INTERVAL 6 HOUR),(4,3,NULL,'contrasena',1,'201.141.22.4',NOW()-INTERVAL 1 DAY);
-- Avisos de ejemplo para la campana (el sistema crea los reales solo)
INSERT IGNORE INTO notificaciones (id_usuario,tipo,titulo,cuerpo,url,clave,leida,enviada_push,creado) VALUES
(1,'vencido','Pagaré vencido: Luis Fernando Díaz Mora','Pagaré 1 de 3 por $11,000.00 venció. Revisa si ya pagó.','expediente.php?id=3','demo-2',0,1,NOW()-INTERVAL 1 DAY),
(1,'sistema','Bienvenido a las notificaciones','Activa los avisos en este dispositivo desde la campana.','ajustes.php','demo-3',1,1,NOW()-INTERVAL 3 DAY);
-- Estado de las llaves de ejemplo (el administrador activa o revoca)
UPDATE credenciales_webauthn SET estado='activa', revisada_por=1, revisada_en=NOW()-INTERVAL 20 DAY WHERE id IN (1,2,3,4,5,7,9);
UPDATE credenciales_webauthn SET estado='revocada', revisada_por=1, revisada_en=NOW()-INTERVAL 5 DAY WHERE id = 6;
-- ids 8 y 10 quedan «Pendiente»

-- Pagarés ya liquidados (autorizados con llave)
UPDATE pagares SET estatus='pagado', fecha_estatus='2026-04-09 12:10:00', nota_estatus='Transferencia SPEI' WHERE id IN (1,2,6);

INSERT IGNORE INTO bitacora_auditoria (id,id_usuario,accion,id_cliente,numero_pagare,detalle,id_credencial,credencial_nombre,ip,navegador,resultado,creado) VALUES
(1,1,'activar_llave',NULL,NULL,'«YubiKey 5C» de Lic. Juan Pérez Morales',NULL,NULL,'189.203.10.5','Chrome / Windows','exitoso','2026-03-10 09:00:00'),
(2,2,'liquidar',1,1,'Pagaré 1/3 de Roberto Martínez García por $15,000.00 · Transferencia SPEI',5,'YubiKey 5C','189.203.10.8','Chrome / Windows','exitoso','2026-04-09 12:10:00'),
(3,2,'liquidar',1,2,'Pagaré 2/3 de Roberto Martínez García por $15,000.00 · Transferencia SPEI',5,'YubiKey 5C','189.203.10.8','Chrome / Windows','exitoso','2026-07-09 10:30:00'),
(4,3,'liquidar',3,1,'Pagaré 1/4 de Jorge Luis Sánchez Reyes por $15,500.00',7,'Face ID · iPad','201.141.22.4','Safari / iPadOS','exitoso','2026-05-19 17:45:00'),
(5,3,'cancelar',3,2,'No se detectó la llave a tiempo o se canceló',NULL,NULL,'201.141.22.4','Safari / iPadOS','cancelado','2026-11-27 11:02:00'),
(6,2,'condonar',2,1,'La llave usada no está activa para tu cuenta',6,'Windows Hello · PC escritorio','189.203.10.8','Edge / Windows','fallido','2026-11-28 09:15:00'),
(7,1,'revocar_llave',NULL,NULL,'«Windows Hello · PC escritorio» de Lic. Juan Pérez Morales',NULL,NULL,'189.203.10.5','Chrome / Windows','exitoso','2026-11-25 18:20:00');
SET FOREIGN_KEY_CHECKS = 1;
