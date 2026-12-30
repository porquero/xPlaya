-- Recuperacion de contrasena por correo. No se puede correr dos veces (CREATE TABLE).

CREATE TABLE xplaya_password_reset (
    token_hash CHAR(64)    NOT NULL,
    user_id    VARCHAR(24) NOT NULL,
    expires_at DATETIME    NOT NULL,
    used_at    DATETIME    NULL,
    created_at DATETIME    NOT NULL,
    PRIMARY KEY (token_hash),
    KEY idx_password_reset_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('es-29f1eb866ee34d52', 'Ui.olvidasteTuContrasena', 'es_ES', '¿Olvidaste tu contraseña?'),
    ('en-29f1eb866ee34d52', 'Ui.olvidasteTuContrasena', 'en_US', 'Forgot your password?'),
    ('es-fbb353da26a7b5e8', 'Ui.recuperarContrasena', 'es_ES', 'Recuperar contraseña'),
    ('en-fbb353da26a7b5e8', 'Ui.recuperarContrasena', 'en_US', 'Recover password'),
    ('es-91aa0346c28b29d7', 'Ui.recuperarContrasenaEnviado', 'es_ES', 'Si el correo tiene una cuenta, te enviamos un enlace para cambiar la contraseña.'),
    ('en-91aa0346c28b29d7', 'Ui.recuperarContrasenaEnviado', 'en_US', 'If that address has an account, we sent it a link to change the password.'),
    ('es-1edc73561d5dd5e4', 'Ui.recuperarContrasenaAsunto', 'es_ES', 'Cambia tu contraseña'),
    ('en-1edc73561d5dd5e4', 'Ui.recuperarContrasenaAsunto', 'en_US', 'Change your password'),
    ('es-8a94876557c9fb20', 'Ui.recuperarContrasenaTexto', 'es_ES', 'Para elegir una contraseña nueva abre este enlace. Vale por una hora. Si no lo pediste, ignora este correo.'),
    ('en-8a94876557c9fb20', 'Ui.recuperarContrasenaTexto', 'en_US', 'Open this link to choose a new password. It works for one hour. If you did not ask for it, ignore this message.'),
    ('es-61995502ab1bc202', 'Ui.enviarEnlace', 'es_ES', 'Enviar enlace'),
    ('en-61995502ab1bc202', 'Ui.enviarEnlace', 'en_US', 'Send link'),
    ('es-2780fe89a3582c06', 'Ui.volverAlInicioDeSesion', 'es_ES', 'Volver al inicio de sesión'),
    ('en-2780fe89a3582c06', 'Ui.volverAlInicioDeSesion', 'en_US', 'Back to log in'),
    ('es-31f7d5f2bf80b529', 'Ui.contrasenaNueva', 'es_ES', 'Contraseña nueva'),
    ('en-31f7d5f2bf80b529', 'Ui.contrasenaNueva', 'en_US', 'New password'),
    ('es-31896c24bf582dfc', 'Ui.contrasenaCambiada', 'es_ES', 'Tu contraseña quedó cambiada.'),
    ('en-31896c24bf582dfc', 'Ui.contrasenaCambiada', 'en_US', 'Your password was changed.'),
    ('es-eae21d98802dcfeb', 'Ui.enlaceVencido', 'es_ES', 'El enlace ya se usó o venció. Pide uno nuevo.'),
    ('en-eae21d98802dcfeb', 'Ui.enlaceVencido', 'en_US', 'The link was already used or expired. Ask for a new one.'),
    ('es-ea92a6ce71c94bbc', 'Ui.pedirOtroEnlace', 'es_ES', 'Pedir otro enlace'),
    ('en-ea92a6ce71c94bbc', 'Ui.pedirOtroEnlace', 'en_US', 'Ask for another link'),
    ('es-c3440c643b26fb3f', 'Ui.contrasenasDistintas', 'es_ES', 'Las contraseñas no coinciden.'),
    ('en-c3440c643b26fb3f', 'Ui.contrasenasDistintas', 'en_US', 'The passwords do not match.'),
    ('es-7b08b94f7f010e5a', 'Ui.contrasenaLargo', 'es_ES', 'La contraseña debe tener entre 8 y 72 caracteres.'),
    ('en-7b08b94f7f010e5a', 'Ui.contrasenaLargo', 'en_US', 'The password needs 8 to 72 characters.'),
    ('es-cb18cc9c5922d0c2', 'Ui.repiteContrasena', 'es_ES', 'Repite la contraseña'),
    ('en-cb18cc9c5922d0c2', 'Ui.repiteContrasena', 'en_US', 'Repeat the password');
