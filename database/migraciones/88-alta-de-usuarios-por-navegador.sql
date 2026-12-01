-- Alta de usuarios por navegador (entities/User/new).
-- Solo datos: etiquetas en español e inglés de User. INSERT IGNORE respeta
-- cualquier etiqueta que ya hayas editado a mano. No hay cambio de esquema.

INSERT IGNORE INTO xplaya_label (id, label_key, locale, label) VALUES
    ('lbl-usr-es', 'User', 'es_ES', 'Usuario'),
    ('lbl-usr-en', 'User', 'en_US', 'User'),
    ('lbl-usr-pl-es', 'User.plural', 'es_ES', 'Usuarios'),
    ('lbl-usr-pl-en', 'User.plural', 'en_US', 'Users'),
    ('lbl-usr-nm-es', 'User.name', 'es_ES', 'Nombre'),
    ('lbl-usr-nm-en', 'User.name', 'en_US', 'Name'),
    ('lbl-usr-em-es', 'User.email', 'es_ES', 'Correo'),
    ('lbl-usr-em-en', 'User.email', 'en_US', 'Email'),
    ('lbl-usr-ut-es', 'User.userType', 'es_ES', 'Tipo de usuario'),
    ('lbl-usr-ut-en', 'User.userType', 'en_US', 'User type'),
    ('lbl-usr-ia-es', 'User.isActive', 'es_ES', 'Activo'),
    ('lbl-usr-ia-en', 'User.isActive', 'en_US', 'Active');
