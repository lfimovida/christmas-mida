import { FaSpinner } from "react-icons/fa";
import { IoMdArrowDropdown } from "react-icons/io";
import { useForm } from "@inertiajs/react";
import { FaSearch } from "react-icons/fa";
import { Card, CardContent } from "../ui/card";
import { Button } from "../ui/button";
import { Checkbox } from "../ui/checkbox";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "../ui/tabs";
import { useCallback, useState } from "react";
import { FileX, FolderPlus, Save, X } from "lucide-react";
import { Popover, PopoverContent, PopoverTrigger } from "../ui/popover";
import { useMutation, useQueryClient } from "@tanstack/react-query";
import { Skeleton } from "../ui/skeleton";
import { CardComission } from "./aux/cardCarmission";
import { TabContentGroup } from "./aux/tabContentGroupList";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "../ui/dialog";
import { formatarCurrency } from "@/lib/format-currency";
import { formatDatePt } from "@/lib/formatPtDate";
import { createCommissionGroup } from "@/services/comissions-group/create-comission-group";
import { handleToast } from "../toast";


const OPTIONSFILTER = [
    { id: '', label: 'Todos', value: 'TODOS' },
    { id: 'pending-receipt', label: 'Pendente de Recibo', value: 'PENDENTE DE RECIBO' },
    { id: 'pending-payment', label: 'Pendente de Pagamento', value: 'PENDENTE DE PAGAMENTO' },
];

export default function ComissaoMonth({ commissionPolicies = [], pendingReceipt = [], pendingPayment = [], paid = [] }) {
    const queryClient = useQueryClient();
    const [searchStatus, setSearchStatus] = useState('');
    const [searchPolicy, setSearchPolicy] = useState('');
    const [selectedCommissionIds, setSelectedCommissionIds] = useState([]);
    const [isLoadingComission, setIsLoadingComission] = useState(false);
    const [nameComissionGroup, setNameComissionGroup] = useState('');

    // Novo estado para controlar o Dialog
    const [isGroupDialogOpen, setIsGroupDialogOpen] = useState(false);

    const stateActualy = (value) => {
        let status;

        switch (value) {

            case '':
                status = 'Todos';
                break;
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


    // Filtrar dados localmente baseado no status selecionado
    const getFilteredCommissions = () => {
        let dataToFilter = commissionPolicies;
        
        // Filtrar por status
        if (searchStatus) {
            switch (searchStatus) {
                case 'pending-receipt':
                    dataToFilter = pendingReceipt;
                    break;
                case 'pending-payment':
                    dataToFilter = pendingPayment;
                    break;
                case 'paid':
                    dataToFilter = paid;
                    break;
                default:
                    dataToFilter = commissionPolicies;
            }
        }
        
        // Filtrar por número da apólice
        if (searchPolicy) {
            dataToFilter = dataToFilter.filter(commission => 
                commission.policy_number.toLowerCase().includes(searchPolicy.toLowerCase())
            );
        }
        
        return dataToFilter;
    };

    const filteredCommissions = getFilteredCommissions();
    const isLoading = false; // Não há loading pois os dados vêm das props
    const status = 'success'; // Sempre sucesso pois os dados vêm das props

    const handleToggleCommission = (commissionId) => {
        setSelectedCommissionIds(prev => {
            const newSelection = prev.includes(commissionId)
                ? prev.filter(id => id !== commissionId)
                : [...prev, commissionId];


            return newSelection;
        });
    };


    const getSelectedCommissions = () => {
        return filteredCommissions.filter(commission =>
            selectedCommissionIds.includes(commission.id)
        );
    };


    const calculateTotal = () => {
        const selectedCommissions = getSelectedCommissions();
        return selectedCommissions.reduce((sum, commission) => sum + commission.total_commission, 0);
    };

    const { mutateAsync: createGroup } = useMutation({
        mutationKey: ['create-group-comission'],
        mutationFn: createCommissionGroup,
        onSuccess: () => {
            queryClient.refetchQueries({
                queryKey: ['group-receipt-list'],
            });
        }
    })

    // Salvar o agrupamento
    const handleSaveGroup = async () => {
        if (!nameComissionGroup.trim()) {

            handleToast({ message: "Por favor, informe um nome para o agrupamento", type: 'info' });
            return;
        }

        try {
            setIsLoadingComission(true);


            await createGroup({
                name: nameComissionGroup,
                commission_ids: selectedCommissionIds,
                total_value: calculateTotal()
            })

            // Limpar seleções e fechar o diálogo após sucesso
            setSelectedCommissionIds([]);
            setNameComissionGroup("");
            setIsGroupDialogOpen(false);

            // Mostrar alguma notificação de sucesso aqui
            handleToast({ message: 'Agrupamento criado com sucesso!', type: 'success', description: 'Acesse a guia Meus Recibos para ver ao agrupamento.' });
        } catch (error) {
            console.error("Erro ao criar agrupamento:", error);
            // Mostrar notificação de erro
        } finally {
            setIsLoadingComission(false);
        }
    };


    const handleCheckboxChangeByFilter = useCallback((value) => {
        setSearchStatus(value);
    }, [searchStatus])

    const renderGroupButton = () => {
        if (selectedCommissionIds.length > 0) {
            return (
                <div className="w-full p-4 rounded-lg mb-4 flex justify-between items-center">
                    <div>
                        <span className="font-medium">{selectedCommissionIds.length} comissões selecionadas</span>
                        <span className="ml-4 text-sm text-gray-500">
                            Total: <span className="font-medium">{formatarCurrency(calculateTotal())}</span>
                        </span>
                    </div>
                    <Button
                        onClick={() => setIsGroupDialogOpen(true)}
                        className="bg-lf-orange hover:bg-orange-600 text-white"
                    >
                        <FolderPlus size={16} className="mr-2" /> Agrupar Comissões
                    </Button>
                </div>
            );
        }
        return null;
    };







    const { get } = useForm();

    const lastPayments = () => {
        return get("/comissoes/last");
    };

    return (
        <>
            <section className="w-full">
                <div className="relative w-full">
                    <input
                        type="text"
                        className="w-full h-[3.625rem] rounded-full p-4 px-6 border-none text-sm "
                        placeholder="Procura um título de recibo..."
                        value={searchPolicy}
                        onChange={(e) => setSearchPolicy(e.target.value)}
                    />
                    <div className="px-8 bg-white rounded-full overflow-hidden  absolute h-full z-10 right-0 top-0 flex items-center">
                        <FaSearch className=" text-lf-blue" size={24} />
                    </div>
                </div>
                <div className="mt-7 flex flex-col gap-2">
                    <div className="flex items-end gap-2 ">
                        <div className="flex flex-col">
                            <span className="text-xs uppercase text-lf-orange">Comissões</span>
                            <span className="text-2xl uppercase text-lf-blue font-black">A Mostrar - </span>
                        </div>
                        <Popover>
                            <PopoverTrigger asChild>
                                <Button className='bg-transparent text-lf-blue font-bold text-2xl p-0 hover:bg-transparent items-center gap-2 h-8'>
                                    <span>{stateActualy(searchStatus)}</span>
                                    <IoMdArrowDropdown className="text-lf-orange w-12 h-12" />
                                </Button>
                            </PopoverTrigger>
                            <PopoverContent className="w-80 border-none rounded-lg">
                                <div className="flex flex-col gap-2">
                                    {OPTIONSFILTER.map((option) => (
                                        <div key={option.id} className="flex items-center gap-2">
                                            <Checkbox
                                                id={option.id}
                                                className="border-orange-500 data-[state=checked]:bg-orange-500 data-[state=checked]:border-none"
                                                checked={searchStatus === option.value}
                                                onCheckedChange={() => handleCheckboxChangeByFilter(option.id)}
                                            />
                                            <label htmlFor={option.id}>{option.label}</label>
                                        </div>
                                    ))}
                                </div>
                            </PopoverContent>
                        </Popover>
                    </div>

                </div>

                <div className="mt-7 w-full ">

                    <Tabs defaultValue="not-pay" className="w-full border-0 ">

                        <TabsList className='w-full gap-2 flex justify-end ml-[3.5px] mb-[-12px]  bg-lf-background-blue border-0 shadow-none'>
                            <TabsTrigger
                                value="my-receipt"
                                className='transition ease-in-out group text-xs text-lf-blue bg-white p-8 border-0 border-none rounded-t-2xl 
                            data-[state=active]:shadow-none group-data-[state=active]:py-12 data-[state=active]:text-lf-blue font-normal data-[state=active]:font-bold'>
                                <span className="group-data-[state=active]:mb-12 transition">
                                    MEUS <br /> RECIBOS
                                </span>
                            </TabsTrigger>
                            <TabsTrigger
                                value="not-pay"
                                onClick={() => setSearchStatus('')}
                                className='transition ease-in-out group text-xs text-lf-blue bg-white p-8 border-0 border-none rounded-t-2xl 
                            data-[state=active]:shadow-none group-data-[state=active]:py-12 data-[state=active]:text-lf-blue font-normal data-[state=active]:font-bold'>
                                <span className="group-data-[state=active]:mb-12 transition">
                                    PAGAMENTOS <br /> POR EFETUAR
                                </span>
                            </TabsTrigger>
                            <TabsTrigger
                                value="pay"
                                onClick={() => setSearchStatus('paid')}
                                className='transition ease-in-out group text-xs text-lf-blue bg-white p-8 border-0 border-none rounded-t-2xl 
                            data-[state=active]:shadow-none group-data-[state=active]:py-12 data-[state=active]:text-lf-blue font-normal data-[state=active]:font-bold '>
                                <span className="group-data-[state=active]:mb-12 transition">
                                    PAGAMENTOS <br />EFETUADOS
                                </span>

                            </TabsTrigger>
                        </TabsList>

                        {/* GROUP TAB */}
                        <TabContentGroup tabValue='my-receipt' nameGroup={searchPolicy} statusGroup={searchStatus} />


                        <TabsContent value="not-pay">

                            <Card className="border-0 border-none shadow-none rounded-3xl">
                                <CardContent className='py-5 px-10 '>
                                    {renderGroupButton()}
                                    {
                                        isLoading ? (
                                            <div className="flex flex-col w-full h-64 items-center justify-center gap-2">
                                                <FaSpinner size={32} className="text-lf-blue animate-spin" />
                                                <span className="text-sm text-center">Carregando Comissões</span>
                                            </div>
                                        ) : (
                                            <div
                                                className="container flex flex-col gap-1 items-center justify-center mt-4 relative
                                            max-[1024px]:w-full
                                            max-[375px]:flex
              "
                                            >
                                                {status === "pending" ? (
                                                    <div className="flex flex-col w-full gap-4 max-[870px]:mt-12">
                                                        {[...Array(6)].map((_, index) => (
                                                            <div key={`skeleton-${index}`} className="flex w-full items-center justify-between gap-4">
                                                                <Skeleton className='w-full h-14 rounded-lg' />
                                                                <Skeleton className='w-full h-14 rounded-lg' />
                                                                <Skeleton className='w-full h-14 rounded-lg' />
                                                                <Skeleton className='w-full h-14 rounded-lg' />
                                                                <Skeleton className='w-full h-14 rounded-lg' />
                                                                <Skeleton className='w-full h-14 rounded-lg' />
                                                            </div>
                                                        ))}
                                                    </div>
                                                ) : status === "error" ? (
                                                    <div className="flex flex-col items-center justify-center w-full">
                                                        <X size={128} className="text-nr-slate-100 opacity-20" />
                                                        <span className="text-nr-slate-100 ">
                                                            {error && error.message}
                                                        </span>
                                                    </div>
                                                ) : (
                                                    filteredCommissions.length === 0 ? (
                                                        <div className="flex flex-col items-center justify-center w-full gap-2 mt-4">
                                                            <FileX size={64} className="text-slate-400 " />
                                                            <span className="py-2 text-base text-slate-400">
                                                                Não tem comissões!!
                                                            </span>
                                                        </div>
                                                    ) : (
                                                        <div className="space-y-4 w-full">
                                                            {filteredCommissions.map((item, index) => {
                                                                if (item.status !== 'paid') {
                                                                    return (
                                                                        <CardComission
                                                                            key={`comission-${index + item.id}`}
                                                                            id={`comission-${index + item.id}`}
                                                                            onCheckBoxSelected={() => handleToggleCommission(item.id)}
                                                                            date={item.created_at}
                                                                            name={item.policy_number}
                                                                            value={item.total_commission}
                                                                            statusSelected={item.status}
                                                                            isChecked={selectedCommissionIds.includes(item.id)}
                                                                            onCheckedChange={() => handleToggleCommission(item.id)}
                                                                            idSelected={item.id}
                                                                            data={item}
                                                                        />)
                                                                }
                                                                return null;
                                                            })}
                                                        </div>
                                                    )
                                                )}
                                            </div>
                                        )
                                    }

                                </CardContent>
                            </Card>

                        </TabsContent>

                        <TabsContent value="pay" className='shadow-none border-0 border-none'>
                            <Card className="border-0 border-none shadow-none rounded-3xl">
                                <CardContent className='py-5 px-10 '>

                                    {
                                        isLoading ? (
                                            <div className="flex flex-col w-full h-64 items-center justify-center gap-2">
                                                <FaSpinner size={32} className="text-lf-blue animate-spin" />
                                                <span className="text-sm text-center">Carregando Comissões</span>
                                            </div>

                                        ) : (
                                            <div
                                                className="container flex flex-col gap-1 items-center justify-center mt-4 relative
                                                    max-[1024px]:w-full
                                                    max-[375px]:flex
                                                    "
                                            >
                                                {status === "pending" ? (
                                                    <div className="flex flex-col w-full gap-4 max-[870px]:mt-12">
                                                        {[...Array(6)].map((_, index) => (
                                                            <div key={`skeleton-outer-${index}`} className="flex flex-col w-full gap-4 max-[870px]:mt-12">
                                                                {[...Array(6)].map((_, innerIndex) => (
                                                                    <div key={`skeleton-inner-${index}-${innerIndex}`} className="flex w-full items-center justify-between gap-4">
                                                                        <Skeleton className='w-full h-14 rounded-lg' />
                                                                        <Skeleton className='w-full h-14 rounded-lg' />
                                                                        <Skeleton className='w-full h-14 rounded-lg' />
                                                                        <Skeleton className='w-full h-14 rounded-lg' />
                                                                        <Skeleton className='w-full h-14 rounded-lg' />
                                                                        <Skeleton className='w-full h-14 rounded-lg' />
                                                                    </div>
                                                                ))}
                                                            </div>
                                                        ))}
                                                    </div>
                                                ) : status === "error" ? (
                                                    <div className="flex flex-col items-center justify-center w-full">
                                                        <X size={128} className="text-nr-slate-100 opacity-20" />
                                                        <span className="text-nr-slate-100 ">
                                                            {error && error.message}
                                                        </span>
                                                    </div>
                                                ) : (
                                                    paid.length === 0 ? (
                                                        <div className="flex flex-col items-center justify-center w-full gap-2 mt-4">
                                                            <FileX size={64} className="text-slate-400 " />
                                                            <span className="py-2 text-base text-slate-400">
                                                                Não tem comissões!!
                                                            </span>
                                                        </div>
                                                    ) : (
                                                        <div className="space-y-4 w-full">
                                                            {paid.map((item, index) => {
                                                                return (<CardComission
                                                                    key={`comission-${index + item.id}`}
                                                                    id={`comission-${index + item.id}`}
                                                                    onCheckBoxSelected={() => { }}
                                                                    date={item.created_at}
                                                                    name={item.policy_number}
                                                                    value={item.total_commission}
                                                                    statusSelected={item.status}
                                                                    isChecked={false}
                                                                    idSelected={item.id}
                                                                    data={item}
                                                                />)
                                                            })}
                                                        </div>
                                                    )
                                                )}
                                            </div>
                                        )
                                    }

                                </CardContent>
                            </Card>


                        </TabsContent>
                    </Tabs>
                </div>
            </section>


            {/* Dialog para agrupar comissões */}
            <Dialog open={isGroupDialogOpen} onOpenChange={setIsGroupDialogOpen}>
                <DialogContent className="sm:max-w-[500px]">
                    <DialogHeader>
                        <DialogTitle className="text-xl font-semibold text-lf-blue">
                            Agrupar Comissões
                        </DialogTitle>
                    </DialogHeader>

                    <div className="py-4 space-y-4">
                        <div>
                            <label htmlFor="group-name" className="text-sm">Nome do Agrupamento</label>
                            <input
                                id="group-name"
                                value={nameComissionGroup}
                                onChange={(e) => setNameComissionGroup(e.target.value)}
                                placeholder="Ex: Comissões de Maio 2025"
                                className="mt-1 rounded-md w-full"
                                autoFocus
                            />
                        </div>

                        <div className="border rounded-lg p-4">
                            <h3 className="font-medium mb-2">
                                Comissões Selecionadas ({selectedCommissionIds.length})
                            </h3>
                            <div className="space-y-2 max-h-60 overflow-y-auto">
                                {getSelectedCommissions().map(commission => (
                                    <div
                                        key={commission.id}
                                        className="flex justify-between items-center p-2 border-b"
                                    >
                                        <div>
                                            <p className="font-medium">{commission.policy_number}</p>
                                            <p className="text-sm text-gray-500">
                                                {formatDatePt(new Date(commission.created_at))}
                                            </p>
                                        </div>
                                        <p className="font-medium text-lf-blue">
                                            {formatarCurrency(commission.total_commission)}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </div>

                        <div className="bg-lf-light-blue p-4 rounded-lg">
                            <div className="flex justify-between items-center">
                                <span className="font-bold">Valor Total</span>
                                <span className="font-bold text-lf-blue text-xl">
                                    {formatarCurrency(calculateTotal())}
                                </span>
                            </div>
                        </div>
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setIsGroupDialogOpen(false)}
                        >
                            Cancelar
                        </Button>
                        <Button
                            type="button"
                            className="bg-lf-orange hover:bg-orange-600 text-white"
                            onClick={handleSaveGroup}
                            disabled={isLoadingComission || selectedCommissionIds.length === 0}
                        >
                            {isLoadingComission ? (
                                <>
                                    <FaSpinner size={16} className="mr-2 animate-spin" />
                                    Salvando...
                                </>
                            ) : (
                                <>
                                    <Save size={16} className="mr-2" /> Salvar Agrupamento
                                </>
                            )}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>


    );
}
