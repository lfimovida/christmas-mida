import { Card, CardContent } from "@/Components/ui/card";
import { Button } from "@/Components/ui/button";
import { BsEye } from "react-icons/bs";
import { format } from "date-fns";
import { pt } from 'date-fns/locale';
import { formatarCurrency } from "@/lib/format-currency";
import { Group } from "lucide-react";
import { ViewMoreGroup } from "./viewMoreGroup";
import { formatDatePt } from "@/lib/formatPtDate";

export function CardComissionGroup({ id, 
  totalComission, 
  date,
   name, 
   value, 
   statusSelected,
   selectedCard
  }) {


  const stateActualy = (value) => {
    let status;

    switch (value) {
      case 'pending-receipt':
        status = 'Pentende de Recibo';
        break;

      case 'pending-payment':
        status = 'Pendente de Pagamento';
        break;

      case 'paid':
        status = 'Pago';
        break;

      default:
        status = ''
        break;
    }

    return status;
  }

  return (
    <Card key={id} className="w-full bg-lf-light-blue border-none shadow-xl rounded-3xl">
      <CardContent className='p-8 border-0 text-lf-blue'>
        <div className="flex items-center justify-between">
          <div className="flex items-center gap-4">
           
            <Group className="text-lf-orange w-14 h-14" />
            <div className="flex flex-col">
              <span className="font-bold">{name}</span>
              <span className="font-medium">Total de recibos: {totalComission}</span>
            </div>
          </div>

          <div className="flex flex-col">
            <span className="font-bold">Data de emissão</span>
            <span className="font-medium">{formatDatePt(date, "d 'de' MMMM 'de' yyyy")}</span>
          </div>

          <div className="flex flex-col">
            <span className="font-bold">Estado</span>
            <span className="font-medium">{
              stateActualy(statusSelected)
            }</span>
          </div>

          <div className="flex flex-col">
            <span className="font-bold">Valor Total</span>
            <span className="font-medium">{formatarCurrency(value)}</span>
          </div>

          <ViewMoreGroup
          comissionName={name}
          date={date}
          status={stateActualy(statusSelected)}
          value={value}
          id={selectedCard}
          >
            <Button
              variant="outline"
              className="border-none bg-lf-orange text-white font-bold rounded-full p-2 px-4 h-auto hover:bg-orange-600 hover:text-white transition"
            >
              <BsEye size={14} className="mr-1" /> Ver mais
            </Button>
          </ViewMoreGroup>

        </div>
      </CardContent>
    </Card>
  )
}