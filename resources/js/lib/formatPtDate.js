import { format } from "date-fns";
import { pt } from 'date-fns/locale';


export const formatDatePt = (date) => {
  if (!date) return '-';
  return format(new Date(date), "d 'de' MMMM 'de' yyyy", { locale: pt });
};