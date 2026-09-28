import { FaSpinner } from "react-icons/fa";
import { useForm } from "@inertiajs/react";
import { FaSearch } from "react-icons/fa";
import { Card, CardContent } from "../ui/card";
import { Button } from "../ui/button";
import { Checkbox } from "../ui/checkbox";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "../ui/tabs";
import { useState } from "react";
import { FileX, FolderPlus, Save, X, AlertCircle } from "lucide-react";
import { useMutation, useQueryClient } from "@tanstack/react-query";
import { Skeleton } from "../ui/skeleton";
import { TabContentMonthlySummaries } from "./TabContentMonthlySummaries";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "../ui/dialog";
import { formatarCurrency } from "@/lib/format-currency";
import { formatDatePt } from "@/lib/formatPtDate";
import { createCommissionGroup } from "@/services/comissions-group/create-comission-group";
import { handleToast } from "../toast";
import { filterMonthlySummaries } from "@/lib/commissionSummarySearch";



export default function ComissaoMonth({ commissionPolicies = [], pendingReceipt = [], pendingPayment = [], paid = [], monthlySummaries = [], debtBalance = 0, retentionFundTotal = 0 }) {
    const queryClient = useQueryClient();
    const [activeTab, setActiveTab] = useState('my-receipt');
    const [searchPolicy, setSearchPolicy] = useState('');
    const [selectedCommissionIds, setSelectedCommissionIds] = useState([]);
    const [isLoadingComission, setIsLoadingComission] = useState(false);
    const [nameComissionGroup, setNameComissionGroup] = useState('');

    // Novo estado para controlar o Dialog
    const [isGroupDialogOpen, setIsGroupDialogOpen] = useState(false);



    const isSameMonthYear = (dateA, dateB) => {
        return dateA.getMonth() === dateB.getMonth() && dateA.getFullYear() === dateB.getFullYear();
    };

    const isCurrentMonth = (dateLike) => {
        if (!dateLike) return false;
        const parsed = new Date(dateLike);
        if (isNaN(parsed.getTime())) return false;
        return isSameMonthYear(parsed, new Date());
    };

    const filterArrayByCurrentMonth = (arrayToFilter) => {
        return arrayToFilter.filter((commission) => isCurrentMonth(commission.start_date));
    };

    const commissionsCurrentMonth = filterArrayByCurrentMonth(commissionPolicies);
    const pendingReceiptCurrentMonth = filterArrayByCurrentMonth(pendingReceipt);
    const pendingPaymentCurrentMonth = filterArrayByCurrentMonth(pendingPayment);
    const paidCurrentMonth = filterArrayByCurrentMonth(paid);

    // Filtrar dados localmente baseado no status selecionado
    const getFilteredCommissions = () => {
        let dataToFilter = pendingPaymentCurrentMonth; // Default to pending payment for not-pay tab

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
        const byId = new Map(commissionsCurrentMonth.map((commission) => [commission.id, commission]));
        return selectedCommissionIds
            .map((id) => byId.get(id))
            .filter(Boolean);
    };


    const calculateTotal = () => {
        const selectedCommissions = getSelectedCommissions();
        return selectedCommissions.reduce((sum, commission) => sum + (commission?.total_commission || 0), 0);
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

            handleToast({ message: "Indique um nome para o agrupamento", type: 'info' });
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
            handleToast({ message: 'Agrupamento criado com sucesso!', type: 'success', description: 'Aceda ao separador Meus Grupos para ver o agrupamento.' });
        } catch (error) {
            console.error("Erro ao criar agrupamento:", error?.message, error?.response?.status);
            // LF-100369 D8 — antes só ia para a consola e o diálogo fechava o
            // spinner sem dizer que nada tinha sido criado.
            handleToast({
                type: 'error',
                message: 'Não foi possível criar o agrupamento',
                description: error?.response?.data?.message || 'Tente de novo dentro de momentos.',
            });
        } finally {
            setIsLoadingComission(false);
        }
    };



    const renderGroupButton = () => {
        if (selectedCommissionIds.length > 0) {
            return (
                <div className="w-full p-4 rounded-lg mb-4 flex justify-between items-center">
                    <div>
                        <span className="font-medium">{selectedCommissionIds.length} comissões selecionadas</span>
                        <span className="ml-4 text-sm text-neutral-600">
                            Total: <span className="font-medium">{formatarCurrency(calculateTotal())}</span>
                        </span>
                    </div>
                    <Button
                        onClick={() => setIsGroupDialogOpen(true)}
                        className="bg-accent hover:bg-accent-hover text-accent-foreground"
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

    const getReceiptsCommissions = () => {
        const source = commissionsCurrentMonth;
        if (!searchPolicy) return source;
        return source.filter(commission =>
            commission.policy_number.toLowerCase().includes(searchPolicy.toLowerCase())
        );
    };

    // Sort monthly summaries from most recent to oldest
    const allMonthlySummaries = Array.isArray(monthlySummaries)
        ? [...monthlySummaries].sort((a, b) => {
            const byYear = (b?.year || 0) - (a?.year || 0);
            if (byYear !== 0) return byYear;
            return (b?.month || 0) - (a?.month || 0);
        })
        : [];
    // LF-100369 D3 — a pesquisa filtra o que se desenha (os resumos mensais).
    const sortedMonthlySummaries = filterMonthlySummaries(allMonthlySummaries, searchPolicy);
    const searchHasNoResults = searchPolicy.trim() !== "" && allMonthlySummaries.length > 0 && sortedMonthlySummaries.length === 0;

    return (
        <>
            <div className="flex flex-col gap-3 mb-6">
                {debtBalance > 0 && (
                    <Card className="border-red-200 bg-red-50">
                        <CardContent className="py-3 px-4 flex justify-between items-center">
                            <span className="text-sm font-medium text-red-700">Saldo de dívida de cancelados</span>
                            <span className="text-base font-bold text-red-700">{formatarCurrency(debtBalance)}</span>
                        </CardContent>
                    </Card>
                )}
                <Card className="border-neutral-100 bg-neutral-50">
                    <CardContent className="py-3 px-4 flex justify-between items-center">
                        <span className="text-sm font-medium text-neutral-800">Fundo de retenção de cancelados</span>
                        <span className="text-base font-bold text-neutral-800">{formatarCurrency(retentionFundTotal)}</span>
                    </CardContent>
                </Card>
            </div>
            <section className="w-full">
                <div className="relative w-full">
                    <input
                        type="search"
                        aria-label="Procurar comissões por mês, ano ou estado"
                        className="w-full h-[3.625rem] rounded-full p-4 px-6 border border-transparent focus:border-primary focus:ring-2 focus:ring-accent text-sm"
                        placeholder="Procura por mês, ano ou estado (ex.: março 2026, pago)"
                        value={searchPolicy}
                        onChange={(e) => setSearchPolicy(e.target.value)}
                    />
                    <div className="px-8 bg-white rounded-full overflow-hidden  absolute h-full z-10 right-0 top-0 flex items-center">
                        <FaSearch className=" text-accent-ink" size={24} />
                    </div>
                </div>
                <div className="mt-7 flex flex-col gap-2">
                    <div className="flex items-end gap-2 ">
                        <div className="flex flex-col">
                            <span className="text-xs uppercase text-accent-ink">Comissões</span>
                        </div>
                    </div>

                    {false && (
                        <div className="mt-2 flex items-center gap-2 text-neutral-600 text-sm">
                            <AlertCircle size={16} className="text-accent-ink" />
                            <span>Estão a ser mostradas apenas comissões do mês atual.</span>
                        </div>
                    )}

                </div>

                <div className="mt-14 w-full ">
                    {searchHasNoResults ? (
                        <p role="status" className="rounded-2xl bg-white px-6 py-10 text-center text-neutral-700">
                            Nenhum resultado para «{searchPolicy.trim()}».
                        </p>
                    ) : (
                        /* Keep Tabs context (no visible tabs) so content renders correctly */
                        <Tabs defaultValue="my-receipt" className="w-full border-0">
                            <TabContentMonthlySummaries tabValue='my-receipt' monthlySummaries={sortedMonthlySummaries} />
                        </Tabs>
                    )}
                </div>
            </section>


            {/* Dialog para agrupar comissões */}
            <Dialog open={isGroupDialogOpen} onOpenChange={setIsGroupDialogOpen}>
                <DialogContent className="sm:max-w-[500px]">
                    <DialogHeader>
                        <DialogTitle className="text-xl font-semibold text-primary">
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
                                className="mt-1 rounded-full w-full"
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
                                            <p className="text-sm text-neutral-600">
                                                {formatDatePt(new Date(commission.created_at))}
                                            </p>
                                        </div>
                                        <p className="font-medium text-primary">
                                            {formatarCurrency(commission.total_commission)}
                                        </p>
                                    </div>
                                ))}
                            </div>
                        </div>

                        <div className="bg-primary-light p-4 rounded-lg">
                            <div className="flex justify-between items-center">
                                <span className="font-bold">Valor Total</span>
                                <span className="font-bold text-primary text-xl">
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
                            className="bg-accent hover:bg-accent-hover text-accent-foreground"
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
