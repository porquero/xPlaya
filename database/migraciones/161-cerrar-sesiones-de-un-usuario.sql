-- Version de sesion por usuario: al subirla se cierran todas sus sesiones.
-- No se puede correr dos veces (ADD COLUMN).
ALTER TABLE xplaya_user ADD COLUMN session_version INT NOT NULL DEFAULT 0 AFTER is_active;

-- Etiquetas en ingles.
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-ses-cerrar', 'Ui.cerrarSesiones', 'en_US', 'Close sessions'),
    ('en-ses-confirmar', 'Ui.confirmarCerrarSesiones', 'en_US', 'Close all sessions of this person?'),
    ('en-ses-cerradas', 'Ui.sesionesCerradas', 'en_US', 'Sessions closed. The person will have to sign in again.');
