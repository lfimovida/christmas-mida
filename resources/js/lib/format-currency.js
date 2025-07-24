export const formatarCurrency = (value) => {
  return value.toLocaleString('pt-PT', { style: 'currency', currency: 'EUR' });
};