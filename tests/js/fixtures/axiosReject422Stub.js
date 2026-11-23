// LF-101093 — axios for the card fixture: every post answers 422 after a short wait.
const reject = () => new Promise((_, no) => setTimeout(() => no({ response: { status: 422, data: { message: 'O pedido não saiu. Motivo: teste.' } } }), 30));
export default { post: reject, get: reject };
