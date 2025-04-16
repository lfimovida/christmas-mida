import { FaFileAlt } from "react-icons/fa";
import { IoMdArrowDropdown } from "react-icons/io";
import { useForm } from "@inertiajs/react";
import { FaSearch } from "react-icons/fa";
import { Card, CardContent, CardTitle } from "../ui/card";
import { Button } from "../ui/button";
import { Checkbox } from "../ui/checkbox";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "../ui/tabs";
import { useEffect, useMemo, useRef, useState } from "react";
import { Check, FileText, Upload, X } from "lucide-react";
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from "../ui/dialog";
import { Popover, PopoverContent, PopoverTrigger } from "../ui/popover";
import { ImFilesEmpty } from "react-icons/im";


const COMISSIONS = [
    { id: '1', desc: 'Comissão 1', value: 250.00, data: '15 abril, 2025', status: 'Pendente de Recibo' },
    { id: '2', desc: 'Comissão 2', value: 100.00, data: '15 abril, 2025', status: 'Pendente de Recibo' },
    { id: '3', desc: 'Comissão 3', value: 140.00, data: '15 abril, 2025', status: 'Pendente de Recibo' },
    { id: '4', desc: 'Comissão 4', value: 480.00, data: '15 abril, 2025', status: 'Pendente de Recibo' },
    { id: '5', desc: 'Comissão 5', value: 232.49, data: '15 abril, 2025', status: 'Pendente de Recibo' },
    { id: '6', desc: 'Comissão 6', value: 175.50, data: '16 abril, 2025', status: 'Pendente de Pagamento' },
    { id: '7', desc: 'Comissão 7', value: 320.25, data: '16 abril, 2025', status: 'Pendente de Pagamento' },
    { id: '8', desc: 'Comissão 8', value: 95.75, data: '16 abril, 2025', status: 'Pago' },
    { id: '9', desc: 'Comissão 9', value: 410.80, data: '17 abril, 2025', status: 'Pago' },
    { id: '10', desc: 'Comissão 10', value: 156.30, data: '17 abril, 2025', status: 'Pago' },
    { id: '11', desc: 'Comissão 11', value: 267.20, data: '17 abril, 2025', status: 'Pendente de Recibo' },
    { id: '12', desc: 'Comissão 12', value: 189.90, data: '18 abril, 2025', status: 'Pendente de Pagamento' },
    { id: '13', desc: 'Comissão 13', value: 453.75, data: '18 abril, 2025', status: 'Pendente de Pagamento' },
    { id: '14', desc: 'Comissão 14', value: 301.60, data: '19 abril, 2025', status: 'Pago' },
    { id: '15', desc: 'Comissão 15', value: 128.45, data: '19 abril, 2025', status: 'Pendente de Recibo' },
];

const OPTIONSFILTER = [
    { id: 'all', label: 'Todos', value: 'TODOS' },
    { id: 'pending-receipt', label: 'Pendente de Recibo', value: 'PENDENTE DE RECIBO' },
    { id: 'pending-payment', label: 'Pendente de Pagamento', value: 'PENDENTE DE PAGAMENTO' },
    { id: 'paid', label: 'Pago', value: 'PAGO' }
];

export default function ComissaoMonth() {
    //Receipt
    const [selectedItems, setSelectedItems] = useState({});
    const [receipt, setReceipt] = useState({});
    const [uploadFeedback, setUploadFeedback] = useState("");

    //Modal Upload Receipt
    const [uploadModalOpen, setUploadModalOpen] = useState(false);
    const [currentUploadMode, setCurrentUploadMode] = useState(null); // 'single' or 'bulk'
    const [currentComissaoId, setCurrentComissaoId] = useState(null);
    const [selectedFile, setSelectedFile] = useState(null);
    const [isDragging, setIsDragging] = useState(false);


    //Filter
    const [filteredComissions, setFilteredComissions] = useState(COMISSIONS);
    const [selectedOption, setSelectedOption] = useState('TODOS');
    const [searchTerm, setSearchTerm] = useState('');
    const [visibleItems, setVisibleItems] = useState(5);

    const handleCheckboxChangeByFilter = (optionId) => {
        // Encontra a opção selecionada
        const option = OPTIONSFILTER.find(opt => opt.id === optionId);

        // Atualiza o estado com o novo valor
        if (option) {
            setSelectedOption(option.value);
        }
    };

    const handleLoadMore = () => {
        setVisibleItems(prevCount => Math.min(prevCount + 5, COMISSIONS.length));
    };


    const fileInputRef = useRef(null);

    const formatarCurrency = (value) => {
        return value.toLocaleString('pt-PT', { style: 'currency', currency: 'EUR' });
    };

    const allSelected = useMemo(() => {
        return COMISSIONS.every(comission => selectedItems[comission.id]);
    }, [selectedItems]);

    const someSelected = COMISSIONS.some(comission => selectedItems[comission.id]);

    // const totalValue = COMISSIONS
    //     .reduce((total, comission) => total + comission.value, 0);


    const totalValueNotPay = COMISSIONS
        .filter(comission => comission.status === 'Pendente de Pagamento'
            || comission.status === 'Pendente de Recibo')
        .reduce((total, comission) => total + comission.value, 0);

    const totalValuetPay = COMISSIONS
        .filter(comission => comission.status === 'Pago')
        .reduce((total, comission) => total + comission.value, 0);

    const totalValueNotPaySelected = COMISSIONS
        .filter(comission => (comission.status === 'Pendente de Pagamento'
            || comission.status === 'Pendente de Recibo') && selectedItems[comission.id])
        .reduce((total, comission) => total + comission.value, 0);


    const selectedCount = Object.values(selectedItems).filter(Boolean).length;

    const handleCheckboxChange = (id) => {
        setSelectedItems(prev => ({
            ...prev,
            [id]: !prev[id]
        }));
    };

    const handleSelectAllChange = () => {
        if (allSelected) {

            const newSelected = {};
            filteredComissions.forEach(comissao => {
                newSelected[comissao.id] = false;
            });
            setSelectedItems(newSelected);
        } else {

            const newSelected = {};
            filteredComissions.forEach(comissao => {
                newSelected[comissao.id] = true;
            });
            setSelectedItems(newSelected);
        }
    };

    const clearSelections = () => {
        const newSelected = {};
        COMISSIONS.forEach(comission => {
            newSelected[comission.id] = false;
        });
        setSelectedItems(newSelected);
    };

    const handleIndividualUploadClick = (comissionId) => {
        setCurrentUploadMode('single');
        setCurrentComissaoId(comissionId);
        setSelectedFile(null);
        setUploadModalOpen(true);
    };

    const handleBulkUploadClick = () => {
        setCurrentUploadMode('bulk');
        setSelectedFile(null);
        setUploadModalOpen(true);
    };

    const processFile = (file) => {
        if (!file) return;

        setSelectedFile(file);
    };

    const handleDragEnter = (e) => {
        e.preventDefault();
        e.stopPropagation();
        setIsDragging(true);
    };

    const handleDragLeave = (e) => {
        e.preventDefault();
        e.stopPropagation();
        setIsDragging(false);
    };

    const handleDragOver = (e) => {
        e.preventDefault();
        e.stopPropagation();
    };

    const handleDrop = (e) => {
        e.preventDefault();
        e.stopPropagation();
        setIsDragging(false);

        if (e.dataTransfer.files && e.dataTransfer.files.length > 0) {
            processFile(e.dataTransfer.files[0]);
        }
    };

    const handleUploadConfirm = () => {
        if (!selectedFile) return;

        if (currentUploadMode === 'single') {
            // Upload para uma comissão específica
            setReceipt(prev => ({
                ...prev,
                [currentComissaoId]: selectedFile.name
            }));

            setUploadFeedback(`Recibo "${selectedFile.name}" enviado com sucesso para a comissão ${currentComissaoId}`);
        } else if (currentUploadMode === 'bulk') {
            // Upload para todas as comissões selecionadas
            const newRecibos = { ...receipt };

            COMISSIONS.forEach(comission => {
                if (selectedItems[comission.id]) {
                    newRecibos[comission.id] = selectedFile.name;
                }
            });

            setReceipt(newRecibos);
            setUploadFeedback(`Recibo "${selectedFile.name}" enviado com sucesso para ${selectedCount} comissões selecionadas`);
        }

        // Fechar modal e limpar estado
        setUploadModalOpen(false);
        setSelectedFile(null);

        setTimeout(() => {
            setUploadFeedback("");
        }, 5000);

    };

    // Função para remover recibo
    const handleRemoveReceipt = (comissionId) => {
        setReceipt(prev => {
            const newReceipts = { ...prev };
            delete newReceipts[comissionId];
            return newReceipts;
        });
    };

    useEffect(() => {
        let filtered = [...COMISSIONS];

        // Aplica filtro por status
        if (selectedOption !== 'TODOS') {
            const statusMap = {
                'PENDENTE DE RECIBO': 'Pendente de Recibo',
                'PENDENTE DE PAGAMENTO': 'Pendente de Pagamento',
                'PAGO': 'Pago'
            };

            filtered = filtered.filter(comissao =>
                comissao.status === statusMap[selectedOption]
            );
        }

        // Aplica filtro de pesquisa
        if (searchTerm) {
            filtered = filtered.filter(comissao =>
                comissao.desc.toLowerCase().includes(searchTerm.toLowerCase())
            );
        }

        setFilteredComissions(filtered);
    }, [selectedOption, searchTerm]);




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
                        value={searchTerm}
                        onChange={(e) => setSearchTerm(e.target.value)}
                    />
                    <div className="px-8 bg-white rounded-full overflow-hidden  absolute h-full z-10 right-0 top-0 flex items-center">
                        <FaSearch className=" text-lf-blue" size={24} />
                    </div>
                </div>
                <div className="mt-7 flex flex-col gap-2">
                    {uploadFeedback && (
                        <div className="mb-4 p-2 bg-green-100 text-green-700 rounded font-bold px-6 flex items-center justify-between">
                            <div className="flex items-center gap-2">
                                <Check />
                                {uploadFeedback}
                            </div>
                        </div>
                    )}
                    <div className="flex items-end gap-2 ">
                        <div className="flex flex-col">
                            <span className="text-xs uppercase text-lf-orange">Comissões</span>
                            <span className="text-2xl uppercase text-lf-blue font-black">A Mostrar - </span>
                        </div>
                        <Popover>
                            <PopoverTrigger asChild>
                                <Button className='bg-transparent text-lf-blue font-bold text-2xl p-0 hover:bg-transparent items-center gap-2 h-8'>
                                    <span>{selectedOption}</span>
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
                                                checked={selectedOption === option.value}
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

                <div className="mt-7">

                    <Tabs defaultValue="not-pay" className="w-full border-0 ">

                        <TabsList className='w-full gap-2 flex justify-end ml-[3.5px] mb-[-12px]  bg-lf-background-blue border-0 shadow-none'>
                            <TabsTrigger
                                value="not-pay"
                                className='transition ease-in-out group text-xs text-lf-blue bg-white p-8 border-0 border-none rounded-t-2xl 
                            data-[state=active]:shadow-none group-data-[state=active]:py-12 data-[state=active]:text-lf-blue font-normal data-[state=active]:font-bold'>
                                <span className="group-data-[state=active]:mb-12 transition">
                                    PAGAMENTOS <br /> POR EFETUAR
                                </span>
                            </TabsTrigger>
                            <TabsTrigger
                                value="pay"
                                className='transition ease-in-out group text-xs text-lf-blue bg-white p-8 border-0 border-none rounded-t-2xl 
                            data-[state=active]:shadow-none group-data-[state=active]:py-12 data-[state=active]:text-lf-blue font-normal data-[state=active]:font-bold '>
                                <span className="group-data-[state=active]:mb-12 transition">
                                    PAGAMENTOS <br />EFETUADOS
                                </span>

                            </TabsTrigger>
                        </TabsList>

                        <TabsContent value="not-pay">

                            <Card className="border-0 border-none shadow-none rounded-3xl">
                                <CardContent className='py-5 px-10 '>
                                    <CardTitle className="flex flex-col w-full items-start justify-center gap-1 text-lf-blue">
                                        <div className="flex gap-2 items-center justify-between w-full">
                                            <div className="flex items-center space-x-2 mb-4">
                                                <Checkbox
                                                    id="select-all"
                                                    className="border-orange-500 data-[state=checked]:bg-orange-500"
                                                    checked={allSelected && filteredComissions.length > 0}
                                                    onCheckedChange={handleSelectAllChange}
                                                />
                                                <label htmlFor="select-all" className="font-medium text-sm">
                                                    Selecionar todas as comissões
                                                </label>
                                            </div>

                                            <div className="p-4">
                                                <div className="flex flex-col justify-start items-start mb-4">
                                                    <div className="flex gap-2">
                                                        <span className="font-medium text-sm">Selecionados:</span>
                                                        <span className="text-sm font-bold">{selectedCount} comissões</span>
                                                    </div>
                                                    <div className="flex gap-2">
                                                        <span className="font-medium text-sm">Valor a receber:</span>
                                                        <span className="text-sm font-bold ">{formatarCurrency(totalValueNotPay)}</span>
                                                    </div>
                                                </div>

                                                <div className="flex space-x-3">
                                                    <Button
                                                        onClick={handleBulkUploadClick}
                                                        className="bg-lf-orange text-white rounded-full hover:bg-orange-500 transition"
                                                        disabled={!someSelected}
                                                    >
                                                        <Upload size={16} className="mr-2" />

                                                        Enviar recibo para {selectedCount} comissões
                                                        <span className="font-bold">({formatarCurrency(totalValueNotPaySelected)})</span>
                                                    </Button>
                                                    {
                                                        selectedCount > 0 && (
                                                            <Button
                                                                variant="outline"
                                                                onClick={clearSelections}
                                                            >
                                                                Limpar seleção
                                                            </Button>
                                                        )
                                                    }

                                                </div>
                                            </div>

                                        </div>


                                    </CardTitle>
                                    {
                                        filteredComissions.filter(comission => comission.status === "Pendente de Recibo"
                                            || comission.status === "Pendente de Pagamento").length > 0 ?
                                            (
                                                <div className="flex flex-col items-center gap-6 mt-7 w-full">
                                                    {

                                                        filteredComissions
                                                            .filter(comission => comission.status === "Pendente de Recibo"
                                                                || comission.status === "Pendente de Pagamento")
                                                            .slice(0, visibleItems)
                                                            .map(comission => (
                                                                <Card key={comission.id} className="w-full bg-lf-light-blue border-none shadow-xl rounded-3xl">
                                                                    <CardContent className='p-8 border-0 text-lf-blue'>
                                                                        <div className="flex items-center justify-between">
                                                                            <div className="flex items-center gap-4">
                                                                                <Checkbox
                                                                                    id={`comissao-${comission.id}`}
                                                                                    checked={selectedItems[comission.id] || false}
                                                                                    onCheckedChange={() => handleCheckboxChange(comission.id)}
                                                                                    className="border-lf-orange data-[state=checked]:bg-lf-orange data-[state=checked]:border-none"
                                                                                />
                                                                                <FaFileAlt className="text-lf-orange w-16 h-16 transform -scale-x-100 rotate-180" />
                                                                                <div className="flex flex-col">
                                                                                    <span className="font-bold">{comission.desc}</span>
                                                                                    <span className="font-medium">Pdf</span>
                                                                                </div>
                                                                            </div>

                                                                            <div className="flex flex-col">
                                                                                <span className="font-bold">Data de emissão</span>
                                                                                <span className="font-medium">{comission.data}</span>
                                                                            </div>

                                                                            <div className="flex flex-col">
                                                                                <span className="font-bold">Estado</span>
                                                                                <span className="font-medium">{comission.status}</span>
                                                                            </div>

                                                                            <div className="flex flex-col">
                                                                                <span className="font-bold">Valor</span>
                                                                                <span className="font-medium">{formatarCurrency(comission.value)}</span>
                                                                            </div>

                                                                            {receipt[comission.id] ? (
                                                                                <div className="flex items-center space-x-2">
                                                                                    <FileText size={16} className="text-lf-orange" />
                                                                                    <span
                                                                                        className="text-sm text-lf-orange font-bold truncate max-w-xs">{receipt[comission.id]}</span>
                                                                                    <Button
                                                                                        variant="ghost"
                                                                                        onClick={() => handleRemoveReceipt(comission.id)}
                                                                                        className="p-1 h-auto"
                                                                                    >
                                                                                        <X size={14} className="text-red-500" />
                                                                                    </Button>
                                                                                </div>
                                                                            ) : (
                                                                                <Button
                                                                                    variant="outline"
                                                                                    onClick={() => handleIndividualUploadClick(comission.id)}
                                                                                    className="border-none bg-lf-orange text-white font-bold rounded-full p-2 h-auto hover:bg-orange-600 hover:text-white transition"
                                                                                >
                                                                                    <Upload size={14} className="mr-1" /> Inserir Recibo
                                                                                </Button>
                                                                            )}
                                                                        </div>
                                                                    </CardContent>
                                                                </Card>
                                                            ))
                                                    }

                                                    {visibleItems < filteredComissions.filter(comission => comission.status === "Pendente de Recibo"
                                                        || comission.status === "Pendente de Pagamento").length > 0 && (
                                                            <div className="mt-4 text-center">
                                                                <button
                                                                    onClick={handleLoadMore}
                                                                    className="bg-white text-lf-blue border border-lf-blue font-bold 
                                                                rounded-full p-2 w-64 hover:bg-lf-blue hover:text-white transition">
                                                                    Carregar mais
                                                                </button>
                                                            </div>
                                                        )}
                                                </div>
                                            ) :
                                            (
                                                <div className="rounded-lg w-full flex flex-col items-center justify-center p-8">
                                                    <ImFilesEmpty size={64} className="text-gray-200 mb-4" />
                                                    <p className="text-gray-500">Nenhuma comissão encontrada com os filtros selecionados.</p>
                                                </div>
                                            )
                                    }


                                </CardContent>
                            </Card>

                        </TabsContent>

                        <TabsContent value="pay" className='shadow-none border-0 border-none'>
                            <Card className="border-0 border-none shadow-none rounded-3xl">
                                <CardContent className='py-5 px-10 '>
                                    <CardTitle className="flex flex-col w-full items-start justify-center gap-1 text-lf-blue">
                                        <div className="flex gap-2 items-center justify-between w-full">

                                            <div className="p-4">
                                                <div className="flex flex-col justify-start items-start mb-4">
                                                    <div className="flex gap-2">
                                                        <span className="font-medium text-sm">Valor pago:</span>
                                                        <span className="text-sm font-bold ">{formatarCurrency(totalValuetPay)}</span>
                                                    </div>
                                                </div>
                                            </div>

                                        </div>
                                    </CardTitle>
                                    {
                                        filteredComissions.filter(comission => comission.status === "Pago").length > 0 ?
                                            (
                                                <div className="flex flex-col items-center gap-6 mt-7 w-full">
                                                    {
                                                        filteredComissions
                                                            .filter(comission => comission.status === "Pago")
                                                            .slice(0, visibleItems)
                                                            .map(comission => (
                                                                <Card key={comission.id} className="w-full bg-lf-light-blue border-none shadow-xl rounded-3xl">
                                                                    <CardContent className='p-8 border-0 text-lf-blue'>
                                                                        <div className="flex items-center justify-between">
                                                                            <div className="flex items-center gap-4">
                                                                                <Checkbox
                                                                                    id={`comissao-${comission.id}`}
                                                                                    checked={selectedItems[comission.id] || false}
                                                                                    onCheckedChange={() => handleCheckboxChange(comission.id)}
                                                                                    className="border-lf-orange data-[state=checked]:bg-lf-orange data-[state=checked]:border-none"
                                                                                />
                                                                                <FaFileAlt className="text-lf-orange w-16 h-16 transform -scale-x-100 rotate-180" />
                                                                                <div className="flex flex-col">
                                                                                    <span className="font-bold">{comission.desc}</span>
                                                                                    <span className="font-medium">Pdf</span>
                                                                                </div>
                                                                            </div>

                                                                            <div className="flex flex-col">
                                                                                <span className="font-bold">Data de emissão</span>
                                                                                <span className="font-medium">{comission.data}</span>
                                                                            </div>

                                                                            <div className="flex flex-col">
                                                                                <span className="font-bold">Estado</span>
                                                                                <span className="font-medium">{comission.status}</span>
                                                                            </div>

                                                                            <div className="flex flex-col">
                                                                                <span className="font-bold">Valor</span>
                                                                                <span className="font-medium">{formatarCurrency(comission.value)}</span>
                                                                            </div>

                                                                            <Button
                                                                                variant="outline"
                                                                                className="border-none bg-lf-orange text-white font-bold rounded-full p-2 h-auto hover:bg-orange-600 hover:text-white transition"
                                                                            >
                                                                                Ver mais
                                                                            </Button>
                                                                        </div>
                                                                    </CardContent>
                                                                </Card>
                                                            ))
                                                    }
                                                    {visibleItems < filteredComissions.filter(comission => comission.status === "Pago").length && (
                                                        <button
                                                            onClick={handleLoadMore}
                                                            className="bg-white text-lf-blue border border-lf-blue font-bold 
     rounded-full p-2 w-64 hover:bg-lf-blue hover:text-white transition">
                                                            Carregar mais
                                                        </button>
                                                    )
                                                    }


                                                </div>
                                            ) :
                                            (
                                                <div className="rounded-lg w-full flex flex-col items-center justify-center p-8">
                                                    <ImFilesEmpty size={64} className="text-gray-200 mb-4" />
                                                    <p className="text-gray-500">Nenhuma comissão encontrada com os filtros selecionados.</p>
                                                </div>
                                            )
                                    }
                                </CardContent>
                            </Card>
                        </TabsContent>
                    </Tabs>
                </div>
            </section>
            <Dialog open={uploadModalOpen} onOpenChange={setUploadModalOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle className='text-lf-blue font-bold'>Upload de Recibo</DialogTitle>
                        <DialogDescription className='text-slate-400 font-medium'>
                            {currentUploadMode === 'single'
                                ?
                                <span>
                                    Selecione ou arraste o recibo para a comissão
                                    <span className="font-bold"> {currentComissaoId}</span>
                                </span>
                                :
                                <span>
                                    Selecione ou arraste o recibo para &nbsp;
                                    <span className="font-bold">{selectedCount} comissões selecionadas </span>
                                    no valor de <span className="font-bold"> {formatarCurrency(totalValueNotPaySelected)}</span>

                                </span>
                            }
                        </DialogDescription>
                    </DialogHeader>

                    <div
                        className={`border-2 border-dashed rounded-lg p-6 text-center cursor-pointer transition-colors ${isDragging ? 'border-blue-500 bg-blue-50' : 'border-gray-300 hover:border-gray-400'
                            }`}
                        onDragEnter={handleDragEnter}
                        onDragLeave={handleDragLeave}
                        onDragOver={handleDragOver}
                        onDrop={handleDrop}
                        onClick={() => fileInputRef.current?.click()}
                    >
                        <input
                            type="file"
                            ref={fileInputRef}
                            onChange={(e) => e.target.files && processFile(e.target.files[0])}
                            className="hidden"
                            accept=".pdf,.jpg,.jpeg,.png"
                        />

                        <Upload className="mx-auto h-12 w-12 text-gray-400" />

                        <div className="mt-4 text-sm text-gray-600">
                            <p className="font-semibold">Clique para selecionar ou arraste um arquivo</p>
                            <p className="mt-1">Formatos aceitos: PDF, JPG, PNG</p>
                        </div>

                        {selectedFile && (
                            <div className="mt-4 p-2 bg-lf-light-blue border border-blue-200 rounded flex items-center">
                                <FileText size={20} className="text-lf-blue mr-2" />
                                <span className="text-lf-blue flex-1 truncate w-32 font-bold">{selectedFile.name}</span>
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={(e) => {
                                        e.stopPropagation();
                                        setSelectedFile(null);
                                    }}
                                    className="p-1 h-6 w-6"
                                >
                                    <X size={14} />
                                </Button>
                            </div>
                        )}
                    </div>

                    <DialogFooter className="sm:justify-between">
                        <Button
                            variant="outline"
                            onClick={() => setUploadModalOpen(false)}
                            className="rounded-full"
                        >
                            Cancelar
                        </Button>
                        <Button
                            onClick={handleUploadConfirm}
                            disabled={!selectedFile}
                            className={!selectedFile ? 'opacity-50 cursor-not-allowed rounded-full bg-lf-orange' : 'bg-lf-orange rounded-full'}
                        >
                            {selectedFile ? 'Confirmar Upload' : 'Selecione um arquivo'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>

        // <>
        //     <p className="text-lf-orange">FAZER DOWNLOAD DE RECIBO DE</p>
        //     <div
        //         onClick={() => lastPayments()}
        //         className="float-end text-lf-blue cursor-pointer"
        //     >
        //         <b>ÚLTIMOS LEVANTAMENTOS EFETUADOS</b>
        //         <FaAngleDoubleRight className="text-lf-blue mt-1 ml-2 float-right" />
        //     </div>
        //     <p className="text-lf-blue font-bold text-4xl cursor-pointer flex">
        //         <b>JANEIRO - SEMANA 1</b>{" "}
        //         <FaCaretDown className="text-lf-orange text-2xl mt-2 ml-2" />
        //     </p>
        //     <br />
        //     <div className="flex flex-col">
        //         <div className="grid grid-cols-2">
        //             <div className="bg-white p-4 rounded-3xl">
        //                 <p className="text-lf-orange font-bold text-center">
        //                     <b>RECIBO</b>
        //                 </p>
        //                 <br />
        //                 <div className="p-4 h-96 bg-gray-100 rounded-xl flex justify-center items-center">
        //                     <TbPdf className="scale-150" />
        //                 </div>
        //                 <br />
        //                 <p className="text-lf-orange text-center">
        //                     <span className="relative">
        //                         <MdOutlineFileDownload className="absolute right-10 bottom-1" />
        //                         <b>FAZ</b>
        //                     </span>{" "}
        //                     <b>DOWNLOAD AQUI</b>
        //                 </p>
        //             </div>
        //             <div className="pl-10">
        //                 <div className="bg-lf-blue rounded-3xl p-8">
        //                     <p className="text-lf-orange font-bold text-2xl uppercase">
        //                         Detalhes de pagamento
        //                     </p>
        //                     <br />
        //                     <TextInput
        //                         name="policyHolderNIF"
        //                         title="NOME COMPLETO"
        //                         className={`bg-lf-ligth-blue text-lf-blue p-4 max-w-md`}
        //                         titleColor={"text-white"}
        //                     ></TextInput>
        //                     <br />
        //                     <TextInput
        //                         name="policyHolderNIF"
        //                         title="IBAN"
        //                         className={`bg-lf-ligth-blue text-lf-blue p-4 max-w-md`}
        //                         titleColor={"text-white"}
        //                     ></TextInput>
        //                     <br />
        //                     <TextInput
        //                         name="policyHolderNIF"
        //                         title="CARGO"
        //                         className={`bg-lf-ligth-blue text-lf-blue p-4 max-w-md`}
        //                         titleColor={"text-white"}
        //                     ></TextInput>
        //                     <br />
        //                     <PrimaryButton className="mt-5 ml-2 bg-lf-orange rounded-lg">
        //                         CONFIRMAR RECEBIMENTO
        //                     </PrimaryButton>
        //                 </div>
        //             </div>
        //         </div>
        //     </div>
        // </>
    );
}
