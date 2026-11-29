const assert = require('node:assert/strict');
const test = require('node:test');
const client = require('../assets/public/payment-client.js');

const context = {
	event_id: 12, reservation_id: 34,
	request_key: '12345678-1234-1234-1234-123456789abc',
	checkout_nonce: 'a'.repeat(64),
	attempt_key: '87654321-1234-1234-1234-123456789abc'
};
const method = {
	token: 'abcabcab-1234-1234-1234-123456789abc', payment_method_id: 1, bin: '450799',
	card_number: '4111111111111111', security_code: '123'
};

test('exact nine-field body excludes card data, amount and order id', async () => {
	const sent = [];
	const payment = client.create({ context, tokenize: async () => method,
		post: async body => { sent.push(body); return { status: 'pending' }; } });
	assert.equal(await payment.submit(), 'pending');
	assert.match(payment.message, /pendiente de verificación/);
	const body = new URLSearchParams(sent[0]);
	assert.deepEqual([...body.keys()], ['action', 'event_id', 'reservation_id', 'request_key',
		'checkout_nonce', 'attempt_key', 'token', 'payment_method_id', 'bin']);
	assert.equal(body.get('token'), method.token);
	assert.equal(body.get('event_id'), '12');
	assert.equal(sent[0].includes(method.card_number), false);
	assert.equal(body.has('security_code'), false);
	assert.equal(await payment.submit(), 'pending');
	assert.equal(sent.length, 1);
});

test('double click shares one tokenization and one POST', async () => {
	let release;
	let posts = 0;
	const payment = client.create({ context,
		tokenize: () => new Promise(resolve => { release = () => resolve(method); }),
		post: async () => { posts++; return { status: 'uncertain' }; } });
	const first = payment.submit();
	const second = payment.submit();
	await Promise.resolve();
	release();
	assert.equal(await first, 'uncertain');
	assert.equal(await second, 'uncertain');
	assert.equal(await payment.submit(), 'uncertain');
	assert.match(payment.message, /No podemos confirmar/);
	assert.equal(posts, 1);
});

test('network timeout after POST is uncertain and cannot send again', async () => {
	let posts = 0;
	const payment = client.create({ context, tokenize: async () => method,
		post: async () => { posts++; throw new Error('timeout'); } });
	assert.equal(await payment.submit(), 'uncertain');
	assert.equal(await payment.submit(), 'uncertain');
	assert.equal(posts, 1);
});

test('tokenization failure may be retried before any POST', async () => {
	let calls = 0;
	const payment = client.create({ context,
		tokenize: async () => { if (++calls === 1) throw new Error('token failed'); return method; },
		post: async () => ({ status: 'closed' }) });
	assert.equal(await payment.submit(), 'ready');
	assert.equal(await payment.submit(), 'closed');
	assert.match(payment.message, /reserva ya no admite pagos/);
});

test('invalid binding and method data never reach POST', async () => {
	let posts = 0;
	const payment = client.create({ context: { ...context, checkout_nonce: 'bad' },
		tokenize: async () => method, post: async () => { posts++; } });
	assert.equal(await payment.submit(), 'ready');
	assert.equal(posts, 0);
	assert.throws(() => client.payload(context, { ...method, bin: '4111111111111111' }));
});

test('invalid provider response is terminal and creates no second attempt', async () => {
	let posts = 0;
	const payment = client.create({ context, tokenize: async () => method,
		post: () => { posts++; return { status: 'invalid' }; } });
	assert.equal(await payment.submit(), 'invalid');
	assert.match(payment.message, /No se pudo validar/);
	assert.equal(await payment.submit(), 'invalid');
	assert.equal(posts, 1);
});
