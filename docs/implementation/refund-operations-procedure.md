# Reembolsos V1: procedimiento interno

Este flujo cubre sólo el reembolso total de entradas de eventos cancelados. El operador financiero autorizado ejecuta la devolución fuera de WordPress. Casa Eventos no envía una solicitud de reembolso a Payway.

1. En **Eventos → Reembolsos**, abrir cada pedido pagado del evento cancelado. Revisar evento, reserva, pedido Woo, importe, intentos de pago y entradas. Los casos inconsistentes requieren conciliación manual antes de continuar.
2. Pulsar **Preparar reembolso total**. Esto registra una solicitud T6 por todas las entradas y el importe total, incluido el cargo de servicio. No devuelve dinero ni libera cupo. Un segundo clic reutiliza el mismo caso.
3. Gestionar la devolución por el canal financiero autorizado. Registrar sólo el identificador no sensible del caso externo y su estado (**Solicitado externamente**, **Pendiente**, **Falló** o **Incierto**). El sistema guarda una huella del identificador, no su texto. Mantener el identificador completo en el sistema del operador financiero; no ingresar tarjetas, credenciales, tokens ni respuestas del proveedor.
4. Si falla o el resultado es incierto, dejarlo visible para revisión manual. Un caso ya preparado permanece visible aunque el evento se reactive. No afirmar al comprador que recibió el dinero por una confirmación administrativa, por una cancelación del evento ni por el estado Woo.
5. El caso sólo se completa cuando un verificador autenticado del proveedor aporta evidencia coincidente con pedido, solicitud, importe, moneda y referencia al mecanismo T6 `confirm_ticket_refund()`. Actualmente no hay un verificador de reembolsos conectado; la pantalla no ofrece finalización. T6 crea entonces el refund Woo sin despacho al proveedor, invalida entradas y libera cupo de forma auditable. Revisar el estado final de pedido, reserva y entradas.

La pantalla no inicia pagos ni reembolsos y no expone un endpoint público. Las capacidades parciales existentes de T6 quedan fuera de este procedimiento.
