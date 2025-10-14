
import { Card, CardContent } from "@/Components/ui/card";
import { FaFileAlt } from "react-icons/fa";
import { ViewMore } from "./viewMore";
import { ViewMoreCommission } from "./viewMoreCommission";
import { Button } from "@/Components/ui/button";
import { BsEye } from "react-icons/bs";
import { format } from "date-fns";
import { pt } from 'date-fns/locale';
import { formatarCurrency } from "@/lib/format-currency";
import { Checkbox } from "@/Components/ui/checkbox";
import { FileText, FileCheck } from "lucide-react";

export function CardComission({ id, onCheckBoxSelected, date, name, value, statusSelected, isChecked, idSelected, data, hideCheckbox = false }) {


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
            {
              !hideCheckbox && statusSelected === 'pending-receipt' && (
                <Checkbox
                  id={`commission-${id}`}
                  className="border-orange-500 data-[state=checked]:bg-orange-500 data-[state=checked]:border-none"
                  checked={isChecked}
                  onCheckedChange={() => onCheckBoxSelected(id)}
                />
              )
            }



            <FaFileAlt className="text-lf-orange w-16 h-16 transform -scale-x-100 rotate-180" />
            <div className="flex flex-col">
              <span className="font-bold">{name}</span>
              <span className="font-medium">Pdf</span>
            </div>
          </div>

          <div className="flex flex-col">
            <span className="font-bold">Data de emissão</span>
            <span className="font-medium">{format(new Date(date), "d 'de' MMMM 'de' yyyy", { locale: pt })}</span>
          </div>

          <div className="flex flex-col">
            <span className="font-bold">Estado</span>
            <span className="font-medium">{
              stateActualy(statusSelected)
            }</span>
          </div>

          <div className="flex flex-col">
            <span className="font-bold">Valor</span>
            <span className="font-medium">{formatarCurrency(value)}</span>
          </div>

          <div className="flex gap-2">
            <ViewMore
              comissionName={name}
              date={date}
              status={stateActualy(statusSelected)}
              value={value}
              id={idSelected}
              data={data}
            >
              <Button
                variant="outline"
                className="border-none bg-lf-orange text-white font-bold rounded-full p-2 px-4 h-auto hover:bg-orange-600 hover:text-white transition"
                title="Ver apólice individual"
              >
                <FileText size={14} className="mr-1" /> Apólice
              </Button>
            </ViewMore>

            {data?.commission_id && (
              <ViewMoreCommission
                commissionId={data.commission_id}
                month={new Date(date).getMonth() + 1}
                year={new Date(date).getFullYear()}
              >
                <Button
                  variant="outline"
                  className="border-none bg-green-600 text-white font-bold rounded-full p-2 px-4 h-auto hover:bg-green-700 hover:text-white transition"
                  title="Ver resumo mensal com rappel"
                >
                  <FileCheck size={14} className="mr-1" /> Resumo
                </Button>
              </ViewMoreCommission>
            )}
          </div>

        </div>
      </CardContent>
    </Card>

  )
}