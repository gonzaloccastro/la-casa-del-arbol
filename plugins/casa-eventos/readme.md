# Casa Eventos

**Version:** 0.3.0 (T1 commercial configuration; NOT ACCEPTED / NOT INTEGRATED)
**Requires:** WordPress 6.6+ (tested with 7.1.2), PHP 8.0+ (tested with 8.2.29). Event Core works without WooCommerce; T1 commercial configuration requires it. Focused disposable QA used WooCommerce 11.2.0 with HPOS.
**Contract:** `docs/implementation/casa-eventos-contract.md` in the repository.

Eventos de La Casa del Árbol: la entidad Evento, sus categorías, fechas, estados, visibilidad y consultas. Es la única fuente de verdad de los eventos; Home, Agenda y la página del evento leen de acá (fase E2, completa). El theme `la-casa-del-arbol` sigue siendo solo presentación.

El plugin no imprime markup en el frontend: el theme arma la página del evento, la Agenda y los destacados de la Home con la API pública (`Event`, `Queries`). El plugin sí decide visibilidad (noindex, sitemap y búsqueda de los ocultos). T1 crea productos internos solo al guardar un tipo de entrada; todas las ventas propias continúan deshabilitadas.

Caché: la Home, la Agenda y la página del evento se calculan en cada visita con el estado real de los eventos. Si producción usa caché de página completa, revisar su duración o excluir esas páginas antes de publicar (ver `docs/deployment.md` en el repositorio).

## Qué agrega en wp-admin

- **Eventos** (menú): lista con afiche, fecha del evento, categoría, estado efectivo, modalidad y visibilidad. Vistas *Próximos · Pasados · Pausados · Cancelados*, orden por fecha del evento, filtros por mes (del inicio del evento) y por categoría. Marca con "⚠ Datos incompletos" un evento publicado que no cumple las reglas (por ejemplo, creado por WP-CLI).
- **Editor del evento** (Gutenberg):
  - título, descripción (bloques), **Extracto = bajada**, **Imagen destacada = afiche**, **Categorías** (una sola);
  - panel **Datos del evento**: inicio \*, fin, modalidad de acceso \* (venta de entradas · reserva por WhatsApp · venta externa), enlace de venta externa (solo en venta externa), tipo de entrada (paga · entrada libre · a la gorra), texto de entrada, aforo, cierre de venta;
  - panel **Publicación del evento**: activo / pausado / cancelado, visible en la Agenda, destacado en la Home, ID público (UUID, solo lectura).
- **Categorías**: color de la etiqueta (menta / amarillo) y orden. Son filtros generales y estables de la Agenda (Música, Cine, Teatro…), nunca artistas, nombres de eventos, productoras, ciclos ni tipos de entrada. El plugin **no crea categorías**: las carga un administrador.
- **Ajustes**: nombre y dirección del lugar (un solo lugar en V1).

## Roles

- **Programador** (`casa_programador`): la persona que carga y mantiene las fechas. En el menú ve solo **Eventos** (Todos los eventos · Añadir evento) y **Medios**. Al entrar llega a la lista de eventos. La barra superior solo tiene el enlace al sitio público (desde el sitio, "Eventos" vuelve a la lista) y **Salir**. Crea, edita (de cualquier autor), publica, programa, pausa y cancela eventos; elige **una categoría existente**; sube y elige afiches (y edita el texto alternativo de las imágenes que subió). **No** puede borrar eventos, reactivar un evento cancelado, crear/editar/borrar categorías, entrar a Ajustes, ni tocar Entradas, Páginas, usuarios, plugins, temas o ajustes de WordPress.
- **Administrador**: todo lo anterior más borrar eventos, administrar categorías, Ajustes y reactivar cancelados.
- Los roles Editor, Autor y Colaborador de WordPress **no** tienen acceso a Eventos.
- E3.2 ya ofrece el formulario operacional del Programador; el administrador conserva el editor nativo como fallback editorial.
- A9/T1 añade a ambos roles `manage_casa_ticket_types`, `edit_casa_ticket_prices` y `edit_casa_ticket_capacities`, siempre junto al permiso del evento. No añade administración Woo, pedidos, gateway ni refunds. Versión de capabilities 2 mediante el instalador existente.

## T1: configuración comercial local, pendiente de revisión

En la edición operacional E3.2, “Tipos de entrada” permite alta y edición individual: nombre, precio nominal/moneda de la tienda, cupo, activo, corte propio y máximo 1–10. Activo no habilita compra. Aforo permanece en Datos del evento; la suma de tipos puede superarlo. Los formularios comerciales no guardan contenido editorial y avisan sobre cambios pendientes.

`inc/commerce/` es el único módulo que usa APIs Woo. Un producto variable privado por Event ID/UUID, variaciones privadas/virtuales por UUID, sin backorders y sin stock en el padre. Los tipos no se borran; precio/nombre no reescriben pedidos. Esquema comercial 1; no tablas, instalación automática, migración masiva ni checkout.

Guardados: bloqueo MySQL de configuración por evento, snapshot firmado, clave de alta/reintento y verificación posterior. Un error parcial exige revisar los datos guardados, sin rollback prometido. No es un coordinador de reservas; conexiones persistentes/proxies/reconexiones y concurrencia real requieren QA antes de aceptación.

Consumo cero solo con origen/stock firmado por esta instalación, sin cambios externos, pedidos del producto/tipos del evento ni holds observables. Los pedidos ajenos no bloquean ese evento; no es un ledger de reservas. Con consumo desconocido se rechazan nuevos tipos, sets absolutos de stock y reducciones de aforo; se permiten otros campos sin recalcular stock. Datos importados sin prueba y esquemas desconocidos se bloquean. Restauraciones que copien la base y sus secretos requieren revisión manual: la firma no detecta una restauración completa.

Woo ausente: aviso y comandos comerciales denegados, Event Core operativo. Woo desactivado tras configuración: marcador conservador impide cambios de aforo. No modificar tipos desde el editor Woo ni eliminarlos; el servicio de Eventos conserva las referencias.

QA comercial focalizada PASS el 2026-10-16 en el clon descartable: WordPress 7.1.2, PHP 8.2.29, WooCommerce 11.2.0 y HPOS activo. Se verificaron permisos, CRUD real, reintentos, fallo parcial, pedidos ajenos/relacionados, guards de capacidad, Store API y Woo ausente. No se probaron carreras de reservas ni pagos; las ventas siguen cerradas. El sitio original y producción no se tocaron.

Para dar de alta a alguien: Usuarios → Añadir nuevo → Perfil: **Programador**.
- Aviso si la zona horaria del sitio no es una ciudad (Ajustes → Generales → Buenos Aires).

## Reglas

- Los borradores pueden estar incompletos. **Publicar o programar** exige: título, inicio, modalidad, una sola categoría, enlace en venta externa, fin posterior al inicio, aforo ≥ 1 y cierre de venta no posterior al fin. El servidor lo valida (el editor muestra el motivo).
- Fechas: hora local + zona horaria del evento (se captura al primer guardado). Sin fin, el evento dura 3 horas a efectos de "finalizado". Un evento pertenece al día y mes en que **empieza** (domingo 00:30 es domingo).
- Aforo vacío = 100, guardado en el evento. Cierre de venta vacío = 1 hora antes del inicio (se calcula). Puede ser posterior al inicio (con aviso), nunca al fin.
- Estados: *finalizado* se deriva de la fecha. *Pausado* y *cancelado* siguen públicos en la Agenda y sin acciones, y **nunca aparecen en Destacados de la Home ni en "También en la agenda"**. Solo un administrador puede reactivar un evento cancelado. Cancelar nunca reembolsa nada.
- Botón de la página del evento:
  - **Reservar** (WhatsApp) o **Comprar entradas** (venta externa) solo si el evento está activo y tiene destino.
  - **Venta de entradas** propia todavía no existe: el evento se publica sin botón de compra ("Entradas a la venta próximamente"), y el editor lo avisa.
  - El cierre de venta solo aplica a la venta propia de entradas.
- **No visible en la Agenda** (oculto): la página sigue accesible por enlace, pero no se indexa y no aparece en el sitemap ni en la búsqueda del sitio.

## Para desarrolladores

Estructura:

```
casa-eventos.php          bootstrap, activación (roles, rewrite) y desactivación
uninstall.php             preserva contenido y registros comerciales; quita permisos y el cron de recuperación
inc/core/                 Event Core: único código que conoce el esquema (_casa_*)
  schema.php              claves, enumeraciones, defaults (filtrables)
  datetime.php            hora local ↔ GMT, meses, "ahora" (nunca la zona por defecto de PHP)
  state.php               estado efectivo, etiquetas
  validation.php          reglas puras (formato / publicación / avisos)
  enforcement.php         aplica las reglas: REST (editor) y Quick/Bulk Edit
  post-type.php           casa_evento, /evento/{slug}/, sin archivo
  taxonomy.php            casa_categoria + color/orden
  meta.php                register_post_meta (REST tipado, revisiones) + saneo
  sync.php                campos derivados, defaults materializados, acciones
  uuid.php                UUID inmutable y único
  class-event.php         modelo de lectura (Event)
  queries.php             API de consultas (Queries)
  visibility.php          eventos ocultos: noindex, fuera del sitemap y de la búsqueda
  rest.php                campo REST de solo lectura casa_event
  settings.php            opción del lugar
  capabilities.php        capacidades propias de Evento y Categoría, rol Programador (instalación/actualización)
inc/admin/                pantallas; solo usan Event, Queries y funciones de core
  navigation.php          menú y barra del Programador (solo navegación; se carga siempre)
assets/admin/             panel del editor (JS sin build) y CSS de admin
tests/                    pruebas estáticas (no se despliegan)
```

Leer eventos siempre por el modelo y las consultas, nunca por meta:

```php
use CasaEventos\Core\Event;
use CasaEventos\Core\Queries;

$event = Event::get( $post_id );
$event->start();            // DateTimeImmutable en la zona del evento
$event->effective_state();  // draft | scheduled | active | paused | cancelled | finished
$event->is_actionable();    // true solo si está activo

Queries::featured_events( array( 'limit' => 4 ) );   // solo activos: sin pausados ni cancelados
Queries::month_events( Queries::current_month() );   // el mes local: listados, con historia, pausados y cancelados
Queries::adjacent_event_month( '2026-09', -1 );      // mes anterior con eventos (saltea los vacíos)
Queries::adjacent_event_month( '2026-09', 1, array( 'category' => 'cine' ) );   // … de esa categoría
Queries::parse_month( $_GET['mes'] ?? null );        // 'YYYY-MM' válido (1970-01 … 9999-11) o null
Queries::categories();               // todas las categorías (WP_Term[]) en el orden de los chips
Queries::related_events( $event );   // otros próximos, sin pausados ni cancelados (máx. 3)
$event->cta();                       // ¿hay botón? available, mode, reason (estado, no_target, not_on_sale…), url
```

Hooks: `casa_eventos/loaded`, `casa_eventos/event_synced`, `casa_eventos/schedule_changed`, `casa_eventos/event_cancelled`, `casa_eventos/event_reactivated`, `casa_eventos/uuid_regenerated`; filtros `casa_eventos/validate_event`, `casa_eventos/default_capacity`, `casa_eventos/default_duration_minutes`, `casa_eventos/default_sales_close_offset_minutes`, `casa_eventos/fallback_timezone`, `casa_eventos/reactivate_capability`.

Capacidades: el Evento usa las suyas (`edit_casa_eventos`, `publish_casa_eventos`, …) y la categoría `manage/edit/delete/assign_casa_categorias`. Si cambia la definición del rol, subir `CAPS_VERSION` en `inc/core/capabilities.php`: el sitio la vuelve a aplicar en la siguiente carga (las actualizaciones de plugins no ejecutan la activación).

### Pruebas estáticas

Sin WordPress ni base de datos (no reemplazan la QA en un WordPress real):

```
PHP=/ruta/a/php bash plugins/casa-eventos/tests/run-static.sh
```

Corre `php -l`, `node --check`, las pruebas unitarias (`tests/run.php`), los controles de arquitectura (`tests/check-architecture.php`) y la prueba del panel (`tests/event-panel.test.cjs`). La carpeta `tests/` no debe desplegarse; sus scripts salen si no se ejecutan por CLI.

### Cargo de servicio de entradas (T10)

El administrador configura el porcentaje global en **Eventos → Ajustes → Entradas → Cargo de servicio (%)**. El valor inicial es 15,00%; Programador no puede ver ni modificar ese ajuste. Una reserva pública congela el porcentaje y los precios base por tipo. El checkout muestra subtotal, cargo y total antes de enviar el pedido. El cargo se guarda como fee propio de WooCommerce, separado de las líneas de entradas.

El cálculo de ARS usa centavos enteros: se suma primero el subtotal base de todos los tipos y cantidades, se calcula el cargo sobre ese subtotal y se redondea una sola vez al centavo más cercano, con empate hacia arriba. La asignación interna del subtotal base es 70% para artista, redondeada del mismo modo, y el resto para La Casa; el cargo completo pertenece a La Casa. Los pedidos guardan snapshots brutos de subtotal, porcentaje, cargo, total y ambas asignaciones, sin recalcular pedidos anteriores al cambiar el ajuste. Las entradas gratuitas tienen cargo cero.

Los reembolsos T6 incluyen el cargo. Cada unidad recibe una porción determinística del fee según su precio base y el orden de emisión; los reembolsos parciales suman exactamente al cargo original cuando se devuelven todas las unidades. La evidencia financiera externa sigue siendo obligatoria y el gateway no está integrado aquí. Ventas públicas permanecen cerradas por defecto. El checkout de T10 exige ARS, dos decimales y la validación fiscal existente; tipos históricos en USD no se convierten. No se modifica la configuración impositiva del sitio.

### Estado y comunicaciones del comprador V1

La consulta de estado usa POST, la cookie de la sesión de checkout original y la clave de reserva; IDs numéricos solos no autorizan acceso. La consulta caduca a los 30 días de crear la reserva. Es un valor local reversible para limitar exposición de datos de invitados; después se atiende por el contacto de la tienda WooCommerce o, si falta, el email administrativo del sitio. El comprador puede abrir la consulta desde el resumen inicial del pedido mientras conserva esa sesión. No hay enlace de acceso entre dispositivos ni recuperación automática por email.

El estado toma pagos de la reserva y el intento conciliado, y reembolsos del ledger T6 reconciliado con Woo. Un pago incierto requiere verificación; una solicitud de reembolso nunca figura como devolución terminada. Los correos de confirmación y recordatorio conservan sus validaciones de entradas y pago. Un aviso de cancelación sin instrucciones de ingreso se programa para compras pagadas existentes o pagadas después de la cancelación. Los rechazos verificados y tres fallos de entrega de entradas programan avisos de incidencia. El estado de cada aviso se guarda en el pedido Woo; los fallos de envío se reintentan hasta tres veces. Una interrupción tras iniciar el envío queda como `sending` para revisión manual y evita un reenvío automático que podría duplicarlo. La confirmación de entradas también queda `uncertain` después de una interrupción. WordPress cron y el correo configurado deben funcionar para entregar avisos. Ningún aviso activa ventas, pagos o reembolsos.
