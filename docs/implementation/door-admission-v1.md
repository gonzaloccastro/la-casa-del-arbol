# Admisión manual V1: procedimiento de puerta

El administrador descarga **Exportar listado (.xlsx)** desde la pantalla del evento. La hoja incluye una fila por línea de pedido y tipo de entrada. `Compradas` conserva el total histórico; `Habilitadas` indica cuántos ingresos permite esa línea al momento de exportar. Sólo `Admisión = SÍ` con `Habilitadas > 0` permite ingresar. Las filas `NO` quedan como incidencias para consulta y nunca autorizan ingreso. El archivo no contiene importes, moneda, medio de pago ni referencias del proveedor.

## Preparación y distribución

1. Antes de abrir puertas, el administrador comprueba en Eventos que el evento sigue vigente y que no hay pagos, cancelaciones o reembolsos pendientes de conciliar. Descarga un XLSX nuevo desde **Compradores y entradas**; la descarga requiere sesión administrativa, permisos de WooCommerce y edición del evento, además de nonce. No hay enlace público permanente.
2. Registra en la copia de trabajo la hora de generación y el ID del evento. Para imprimir el control principal, filtra `Admisión = SÍ`; conserva el XLSX completo con las incidencias para consulta del administrador. La hoja configura columnas amplias y orientación horizontal. Entrega el archivo sólo a la persona responsable de puerta mediante un canal privado acordado por el equipo, o imprime la hoja filtrada. Limita las copias y evita compartirlas por enlaces públicos. El equipo debe identificar cuál es la versión más reciente y retirar las anteriores.
3. Si hay cambios de pago, reembolso o estado del evento después de la generación, suspende el uso de la copia anterior, genera y distribuye una nueva. Si no se puede obtener un listado actualizado, se detiene la admisión afectada hasta que un administrador confirme la evidencia en WooCommerce y Casa Eventos. La hoja es una foto del momento, no una autorización futura.
4. Al cerrar puertas, custodia la planilla marcada conforme a la política interna de datos personales. V1 no guarda marcas de ingreso en WordPress.

## Control de ingreso

- Busca por número de pedido y nombre/apellido; coteja email o teléfono sólo si hace falta distinguir compras. Una línea con dos unidades habilitadas admite como máximo dos personas. Anota en `Ingresos marcados` la cantidad efectivamente ingresada, de 0 a `Habilitadas`, y en `Observaciones` cualquier resolución excepcional. Si llega un grupo parcial, acumula marcas en la misma línea sin superar el máximo.
- Para entradas duplicadas, primero compara pedido, tipo e identificadores. Si son la misma línea o ya se marcó el total, no vuelve a acreditar. Si aparecen dos filas contradictorias o un identificador repetido, pausa la admisión de esas entradas y pide al administrador verificar pedido, reserva y tickets; no sumes las cantidades.
- Si la compra no aparece, revisa el ID de pedido que aporta la persona y solicita al administrador una nueva exportación y verificación del pago y la emisión. Un comprobante, correo o captura por sí solos no autorizan ingreso. No agregues una fila manual como válida sin resolución documentada.
- Un pago pendiente, rechazado o incierto, una emisión incompleta, una conciliación inconsistente o un reembolso no verificado se deriva al administrador. Hasta que la evidencia sea verificada y figure en un nuevo XLSX como `SÍ`, no se admite. No se inicia otro cobro desde puerta.
- Si el evento está cancelado, se suspenden todos los ingresos, aunque un pedido figure pagado. La cancelación no equivale a reembolso. El administrador gestiona la comunicación y el procedimiento de [reembolsos](refund-operations-procedure.md) por separado. Una reactivación no rehabilita tickets ya invalidados.

## Significado de las excepciones

`Incidencia` explica por qué una línea no da acceso: evento cancelado, pedido reembolsado, pago o reserva sin verificación, reembolso por conciliar, o tickets incompletos/inconsistentes. En un reembolso parcial verificado, sólo los identificadores y la cantidad que siguen vigentes aparecen habilitados. Una fila `NO` puede contener información histórica de compra para localizar el caso, pero su cantidad habilitada siempre es cero y no muestra identificadores vigentes.

La exportación usa la validación de reserva pagada y la conciliación de reembolsos de Casa Eventos. El XLSX no cambia pedidos, reservas, cupos, pagos ni reembolsos. No hay QR, check-in digital ni sincronización de marcas entre copias; por eso una sola planilla vigente y una persona responsable de conciliar marcas son requisitos operativos.
