# Capacidades de xPlaya — base para propuestas

Actualizado: 27 de diciembre de 2026.

**Cómo usarlo.** Las secciones 1 a 4 se pueden copiar en una propuesta: elige en
la sección 3 los bloques que correspondan al contexto del cliente. La sección 5
es interna y no se copia. Cuando se agregue o cambie una capacidad, actualiza
este documento.

## 1. Resumen

xPlaya es una plataforma web para digitalizar procesos de negocio. Los datos,
formularios, permisos y reglas se configuran sin programar, por lo que el sistema
se ajusta al proceso de cada organización y puede crecer con él. Cada cliente
tiene su propia instalación y su propia base de datos.

## 2. Capacidades

### A. Registro y organización de la información
- Entidades a medida (clientes, equipos, órdenes, contratos, etc.), con
  relaciones entre ellas.
- Campos de texto, números, moneda con conversión, fecha y hora, sí/no, listas
  con colores, enlaces (correo, teléfono, web, WhatsApp), ubicación, archivos
  adjuntos y tablas de varias filas.
- Campos calculados, obligatorios, de solo lectura, con ayuda contextual,
  validación de formato y campos que aparecen o se exigen según otros.
- Pantallas de listado, detalle y edición con diseño configurable.
- Búsqueda, filtros y orden por columna.
- Importación desde CSV y exportación a CSV.

### B. Flujos de trabajo y automatización
- Reglas automáticas al crear, modificar o eliminar un registro.
- Reglas programadas (por ejemplo, revisar vencimientos cada mañana).
- Fórmulas para cálculos y plazos.
- Aprobaciones y respuestas con botones, definiendo quién puede responder.
- Bloqueo de registros cerrados.
- Reglas de selección (por ejemplo, ofrecer solo productos activos).

### C. Avisos
- Bandeja de avisos dentro del sistema, con contador.
- Envío de avisos por correo.
- Destinatarios por usuario, responsable, equipo o rol.

### D. Informes y documentos
- Tableros con indicadores y gráficos, con desglose hasta los registros.
- Informes dentro de la ficha de un registro y sobre los listados.
- Documentos PDF con plantillas propias (órdenes, cotizaciones, comprobantes
  internos, certificados).

### E. Control, seguridad y privacidad
- Usuarios, roles y equipos.
- Permisos por tipo de información, acción, alcance (propio, equipo, todo) y
  campo.
- Historial de cambios y comentarios en cada registro, y vista general de
  actividad.
- Herramientas para datos personales: consulta y anonimización (Ley 21.719).
- Borrado lógico: lo eliminado no se destruye de la base.

### F. Integración
- API para que otros sistemas lean, creen y actualicen registros.
- Conectores hacia sistemas externos, con envíos en cola y reintentos, y lecturas
  programadas. El alcance depende de la API del sistema externo.

### G. Uso y adopción
- Acceso desde computador y celular por navegador; instalable como aplicación.
- Captura de fotos y de la ubicación desde el celular.
- Español e inglés, modo claro y oscuro, logo propio.
- Menú configurable y guías de ayuda por pantalla.

## 3. Qué incluir según el contexto

| Contexto del cliente | Bloques a destacar |
|---|---|
| Órdenes de trabajo y servicio técnico (taller, lubricentro, mantención) | A, B (estados y aprobaciones), D (orden en PDF), G (fotos) |
| Trabajo en terreno e inspecciones | A, G (fotos, ubicación), B, C |
| Aprobaciones internas (compras, gastos, permisos) | B (botones), C, E (permisos, historial) |
| Atención de reclamos y casos | B (plazos), C (escalamiento), D (indicadores), E |
| Cobranza, contratos y vencimientos | B (reglas programadas), C (correo), D |
| Ventas y CRM | A, D (tableros, cotizaciones), E (equipos) |
| Datos sensibles (salud, denuncias) | E completo |
| Convivencia con sistemas existentes | F, A (importación) |

## 4. Condiciones del servicio

No incluido, salvo que se cotice aparte:
- Facturación o boleta electrónica.
- Envío automático de WhatsApp o SMS (posible mediante un proveedor externo).
- Agenda o calendario visual.
- Portal para clientes finales.
- Firma electrónica.
- Funcionamiento sin conexión y notificaciones push.
- Aplicación nativa de tiendas móviles.

Requisitos de operación: servidor con PHP 8.2 o superior y MariaDB 10.6 o MySQL
8, tareas programadas para automatizaciones y envíos, y una cuenta de correo
saliente para los avisos.

## 5. Notas internas (no copiar en propuestas)

- **Verificar antes de prometer:** conectores, importación CSV y medida de
  minutos en informes no se han probado contra una base real (ver
  `123-fases-pendientes.md`). Probar en una instalación también los avisos, las
  reglas programadas y el uso en celular antes de la primera demostración.
- Las reglas programadas procesan hasta 5.000 registros por ejecución.
- Los conectores no admiten OAuth, certificados de cliente ni SOAP.
- La importación CSV no tiene ensayo previo ni deshacer.
- Los adjuntos tienen lista de extensiones permitidas y tamaño máximo
  configurable.
- Pendiente: asignación por carga o cercanía y cupos.
