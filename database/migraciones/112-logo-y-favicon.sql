-- 112 - Logo y favicon de la aplicación, subidos desde /admin/settings.
-- Correr una sola vez por base (el ALTER TABLE falla si se repite).

ALTER TABLE xplaya_system_setting
    ADD COLUMN logo_light_key VARCHAR(200) NULL,
    ADD COLUMN logo_dark_key VARCHAR(200) NULL,
    ADD COLUMN favicon_key VARCHAR(200) NULL;

-- Etiquetas en inglés (no pisa lo que ya se haya editado).
INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('en-679f60a3fe29f7b4', 'Ui.logoYFavicon', 'en_US', 'Logo and favicon'),
    ('en-a31bdd5647ba90d8', 'Ui.logoFondoClaro', 'en_US', 'Logo (light background)'),
    ('en-18debafef6f9e456', 'Ui.logoFondoClaroAyuda', 'en_US', 'Used in the side menu and on the sign-in screen with the light theme.'),
    ('en-54f69ee08fd8effc', 'Ui.logoFondoOscuro', 'en_US', 'Logo (dark background)'),
    ('en-66f3ce0b80d0981e', 'Ui.logoFondoOscuroAyuda', 'en_US', 'Used in the side menu and on the sign-in screen with the dark theme.'),
    ('en-971e1be524e060ea', 'Ui.favicon', 'en_US', 'Favicon'),
    ('en-e93b127c87cc98f9', 'Ui.faviconAyuda', 'en_US', 'The icon on the browser tab. Square works best.'),
    ('en-adda336abdde7ed2', 'Ui.volverAlPredeterminado', 'en_US', 'Go back to the default'),
    ('en-9305464b3a28d2d9', 'Ui.imagenesAyuda', 'en_US', 'PNG, JPG, GIF, WEBP, SVG (the favicon also accepts ICO). Maximum 1 MB.');
