/* Offline payment adapter. No card fields or provider SDK are loaded by checkout. */
(function (root, factory) {
	if (typeof module === 'object' && module.exports) module.exports = factory();
	else root.CasaPaymentClient = factory();
}(typeof globalThis !== 'undefined' ? globalThis : this, function () {
	'use strict';
	const fields = ['action', 'event_id', 'reservation_id', 'request_key', 'checkout_nonce',
		'attempt_key', 'token', 'payment_method_id', 'bin'];
	const uuid = /^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/i;
	const nonce = /^[a-f0-9]{64}$/;
	const messages = {
		ready: 'El pago todavía no se envió.',
		tokenizing: 'Preparando el pago. Esperá un momento.',
		submitted: 'El intento fue enviado. Esperá la verificación.',
		pending: 'El pago está pendiente de verificación. No vuelvas a pagarlo.',
		closed: 'Esta reserva ya no admite pagos. Consultá con La Casa del Árbol.',
		invalid: 'No se pudo validar la solicitud. Consultá con La Casa del Árbol.',
		uncertain: 'No podemos confirmar el resultado del pago. No lo intentes de nuevo; consultá con La Casa del Árbol.'
	};

	function payload(context, method) {
		if (!context || !method || !Number.isSafeInteger(context.event_id) || context.event_id < 1 ||
			!Number.isSafeInteger(context.reservation_id) || context.reservation_id < 1 ||
			!uuid.test(context.request_key) || !uuid.test(context.attempt_key) ||
			!nonce.test(context.checkout_nonce) || !uuid.test(method.token) ||
			!Number.isSafeInteger(method.payment_method_id) || method.payment_method_id < 1 ||
			!/^[0-9]{6}$/.test(method.bin)) throw new Error('invalid_payment_data');
		return {
			action: 'lcda_ticket_pay', event_id: context.event_id,
			reservation_id: context.reservation_id, request_key: context.request_key,
			checkout_nonce: context.checkout_nonce, attempt_key: context.attempt_key,
			token: method.token, payment_method_id: method.payment_method_id, bin: method.bin
		};
	}

	function create(options) {
		if (!options || typeof options.tokenize !== 'function' || typeof options.post !== 'function') {
			throw new Error('adapter_required');
		}
		let state = 'ready';
		let postStarted = false;
		let inFlight = null;
		return {
			get state() { return state; },
			get message() { return messages[state]; },
			submit() {
				if (inFlight) return inFlight;
				if (state !== 'ready') return Promise.resolve(state);
				state = 'tokenizing';
				inFlight = Promise.resolve().then(() => options.tokenize()).then(method => {
					const data = payload(options.context, method);
					const body = new URLSearchParams();
					fields.forEach(field => body.append(field, String(data[field])));
					postStarted = true;
					state = 'submitted';
					return Promise.resolve(options.post(body.toString())).then(reply => {
						state = reply && ['pending', 'closed', 'invalid', 'uncertain'].includes(reply.status)
							? reply.status : 'uncertain';
						return state;
					});
				}).catch(() => {
					state = postStarted ? 'uncertain' : 'ready';
					return state;
				}).finally(() => { inFlight = null; });
				return inFlight;
			}
		};
	}
	return { create, payload };
}));
