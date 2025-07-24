import jsonServer from 'json-server';
const server = jsonServer.create();
const router = jsonServer.router('./db.json');
const middlewares = jsonServer.defaults();
const port = 3000;

// CORS
server.use((req, res, next) => {
  res.header('Access-Control-Allow-Origin', '*');
  res.header('Access-Control-Allow-Headers', '*');
  res.header('Access-Control-Allow-Methods', '*');
  next();
});

server.use(middlewares);


server.use(function (req, res, next) {
  setTimeout(next, 800);
});

server.use(jsonServer.rewriter({
  '/api/mock/commission_policies': '/commission_policies',
  '/api/mock/commission_totals': '/commission_totals',
  '/api/mock/commission_types': '/commission_types',
  '/api/mock/commission_statuses': '/commission_statuses',
  '/api/mock/commission_receipts': '/commission_receipts',
  '/api/mock/commission_policies/:id': '/commission_policies/:id',
  '/api/mock/commission_totals/:id': '/commission_totals/:id',
  '/api/mock/commission_receipts/:id': '/commission_receipts/:id',
  '/api/mock/commission_groups': '/commission_groups',
  '/api/mock/commission_groups/:id': '/commission_groups/:id',
  '/api/mock/commission_receipts_groups': '/commission_receipts_groups',
  '/api/mock/commission_receipts_groups/:id': '/commission_receipts_groups/:id',
}));


server.use(router);

server.listen(port, () => {
  console.log(`JSON Server está on Fire 🔥 ${port}`);
  console.log(`Rotas`);
  console.log(`http://localhost:${port}/api/mock/commission_policies`);
  console.log(`http://localhost:${port}/api/mock/commission_totals`);
  console.log(`http://localhost:${port}/api/mock/commission_types`);
  console.log(`http://localhost:${port}/api/mock/commission_statuses`);
  console.log(`http://localhost:${port}/api/mock/commission_receipts`);
});