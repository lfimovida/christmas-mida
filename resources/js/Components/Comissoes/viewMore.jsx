import { handleToast } from "@/Components/toast";
import { Button } from "@/Components/ui/button";
import { Popover, PopoverContent, PopoverTrigger } from "@/Components/ui/popover";
import { Sheet, SheetContent, SheetHeader, SheetTrigger } from "@/Components/ui/sheet";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/Components/ui/tabs";
import { formatarCurrency } from "@/lib/format-currency";
import { formatDatePt } from "@/lib/formatPtDate";
import { deleteCommissionReceipt } from "@/services/uploadReceipt/delete-receipt";
import { getCommissionReceipts } from "@/services/uploadReceipt/get-receipt";
import { uploadCommissionReceipt } from "@/services/uploadReceipt/upload-receipt";
import { useMutation, useQuery, useQueryClient } from "@tanstack/react-query";
import { format } from "date-fns";
import { pt } from 'date-fns/locale';
import { Calendar, Eye, LucideBookUser, ReceiptEuroIcon, Trash, Trash2, User, Wallet } from "lucide-react";
import { useState } from "react";
import { useDropzone } from 'react-dropzone';
import { FaSpinner } from "react-icons/fa";
import { maybeCompressImage } from '@/lib/compressImage';
import InvoicePdfGeneratorSingle from "./pdfGeneratorSingle";

export function ViewMore({ children, comissionName, date, status, value, id, data }) {


  const queryClient = useQueryClient();
  const [isUploading, setIsUploading] = useState(false);

  const [uploadedFile, setUploadedFile] = useState(null);
  const [loadingDeleteReceipt, setLoadingDeleteReceipt] = useState('');



  const { data: receipts, refetch: refetchReceipts, isLoading } = useQuery({
    queryKey: ["commission-receipts-single", id],
    queryFn: () => getCommissionReceipts(id),
  });




  const { getRootProps, getInputProps } = useDropzone({
    accept: {
      'application/pdf': ['.pdf'],
      'image/jpeg': ['.jpeg', '.jpg'],
      'image/png': ['.png']
    },
    multiple: false,
    onDrop: async (acceptedFiles) => {
      if (acceptedFiles.length > 0) {
        const file = acceptedFiles[0];
        if (!file.type.startsWith('image/') && file.size > 16 * 1024 * 1024) {
          handleToast({
            message: 'O ficheiro não foi carregado corretamente. Verifique que o tamanho não excede 16MB e tente novamente.',
            type: 'error',
          });
          return;
        }
        try {
          const compressed = await maybeCompressImage(file);
          setUploadedFile(compressed);
        } catch (err) {
          if (err?.imageTooLarge) {
            handleToast({
              message: 'Imagem demasiado grande',
              type: 'error',
              description: 'A imagem excede os limites de processamento do browser. Por favor, redimensione-a antes de carregar.',
            });
          }
        }
      }
    },
    onDropRejected: (fileRejections) => {
      // Lidar com arquivos rejeitados
      if (fileRejections.length > 0) {
        const { errors } = fileRejections[0];
        if (errors[0]?.code === 'file-invalid-type') {
          handleToast({
            message: 'Tipo de ficheiro inválido',
            type: 'error',
            description: 'Os formatos permitidos são PDF, JPEG e PNG.'
          });
        }
      }
    }
  });

  // Função para formatar o tamanho do arquivo
  const formatFileSize = (sizeInBytes) => {
    if (sizeInBytes < 1024) {
      return `${sizeInBytes} bytes`;
    } else if (sizeInBytes < 1024 * 1024) {
      return `${(sizeInBytes / 1024).toFixed(2)} KB`;
    } else {
      return `${(sizeInBytes / (1024 * 1024)).toFixed(2)} MB`;
    }
  };


  // Função para fazer upload do arquivo
  const { mutateAsync: uploadReceipt } = useMutation({
    mutationKey: ['upload-commission-receipt-single'],
    mutationFn: uploadCommissionReceipt,
    onSuccess: () => {
      queryClient.invalidateQueries({
        queryKey: ['commission-receipts', id],
      });
      refetchReceipts();
    }
  });

  // Função para excluir um recibo
  const { mutateAsync: deleteReceipt } = useMutation({
    mutationKey: ['delete-commission-receipt-single'],
    mutationFn: deleteCommissionReceipt,
    onSuccess: () => {
      queryClient.invalidateQueries({
        queryKey: ['commission-receipts', id],
      });
      refetchReceipts();
    }
  });

  // Função para lidar com o upload do arquivo
  const handleUploadFile = async () => {
    if (!uploadedFile) return;

    try {
      setIsUploading(true);

      // Criar um FormData para enviar o arquivo
      const formData = new FormData();
      formData.append('file', uploadedFile);
      formData.append('commission_id', id);

      await uploadReceipt({
        formData,
        commission_id: id
      });

      setUploadedFile(null);
      handleToast({
        message: 'Recibo enviado com sucesso!',
        type: 'success',
        description: 'O recibo foi enviado e associado ao grupo de comissões.'
      });
    } catch (error) {
      console.error('Erro ao fazer upload:', error?.message, error?.response?.status);
      handleToast({
        message: 'Erro ao enviar recibo',
        type: 'error',
        description: 'Ocorreu um erro ao enviar o recibo. Tente novamente.'
      });
    } finally {
      setIsUploading(false);
    }
  };

  // Função para excluir um recibo
  const handleDeleteReceipt = async (receiptId) => {
    try {
      setLoadingDeleteReceipt(receiptId);
      await deleteReceipt(receiptId);
      handleToast({
        message: 'Recibo excluído com sucesso!',
        type: 'success',
        description: 'O recibo foi removido do grupo de comissões.'
      });
      setLoadingDeleteReceipt('');
    } catch (error) {
      console.error('Erro ao excluir recibo:', error?.message, error?.response?.status);
      handleToast({
        message: 'Erro ao excluir recibo',
        type: 'error',
        description: 'Ocorreu um erro ao excluir o recibo. Tente novamente.'
      });
    }
  };

  return (
    <Sheet modal={false}>
      <SheetTrigger asChild>
        {children}
      </SheetTrigger>
      <SheetContent className='rounded-xl shadow-xl mr-2 h-[98%] mt-2 p-0 overflow-hidden border-0'>
        <SheetHeader className='bg-primary overflow-hidden'>
          <div className="flex items-start px-4 py-8 flex-col">
            <h2 className="text-2xl font-medium text-white">Detalhes da comissão</h2>
            <span className="mt-4 uppercase bg-white p-2 text-xs text-accent font-bold rounded-md w-full max-w-[200px]">
              {status}
            </span>
          </div>

        </SheetHeader>

        <Tabs defaultValue="detail" className="w-full border-0 mt-4">
          <TabsList className='flex items-center gap-2 bg-transparent border-b border-b-slate-100 shadow-none'>
            <TabsTrigger value="detail"
              className='data-[state=active]:border-0 
            data-[state=active]:shadow-none 
            data-[state=active]:border-b-2 
            data-[state=active]:rounded-none 
            data-[state=active]:border-b-primary
             data-[state=active]:text-primary
            '>
              Detalhes
            </TabsTrigger>
            <TabsTrigger value="generate-receipt"
              className='data-[state=active]:border-0 
            data-[state=active]:shadow-none 
            data-[state=active]:border-b-2 
            data-[state=active]:rounded-none 
            data-[state=active]:border-b-primary
             data-[state=active]:text-primary'
            >
              Gerar Recibo
            </TabsTrigger>
            <TabsTrigger value="upload"
              className='data-[state=active]:border-0 
               data-[state=active]:shadow-none 
              data-[state=active]:border-b-2 
               data-[state=active]:rounded-none 
               data-[state=active]:border-b-primary
                data-[state=active]:text-primary'
            >
              Upload de Recibo
            </TabsTrigger>
          </TabsList>
          <TabsContent value="detail" className=''>
            <div className="flex  border-b-slate-100 flex-col ">
              <div className="px-4 flex items-center gap-2 mt-4">
                <div className="p-3 bg-sky-100 rounded-lg">
                  <ReceiptEuroIcon className="text-accent" />
                </div>
                <div className="flex flex-col">
                  <span className="font-medium text-primary">ID Comissão:</span>
                  <span className="text-sm">{comissionName}</span>
                  <span className="text-sm font-bold text-primary">Valor: {formatarCurrency(value)}</span>
                </div>
              </div>

              <div className="px-4 flex items-center gap-2 mt-4">
                <div className="p-3 bg-sky-100 rounded-lg">
                  <Calendar className="text-primary" />
                </div>
                <div className="flex flex-col">
                  <span className="font-medium text-primary">Data da emissão</span>
                  <span className="text-sm">{format(new Date(date), "d 'de' MMMM 'de' yyyy", { locale: pt })}</span>
                </div>
              </div>

              <div className="px-4 flex items-center gap-2 mt-4">
                <div className="p-3 bg-sky-100 rounded-lg">
                  <User className="text-primary" />
                </div>

                <div className="flex flex-col">
                  <span className="font-medium text-primary">Nome Completo</span>
                  <span className="text-sm">{data?.user?.name || data?.consultor_name || comissionName || 'N/A'}</span>
                </div>
              </div>

              <div className="px-4 flex items-center gap-2 mt-4">
                <div className="p-3 bg-sky-100 rounded-lg">
                  <Wallet className="text-primary" />
                </div>

                <div className="flex flex-col">
                  <span className="font-medium text-primary">IBAN</span>
                  <span className="text-sm"><span className="font-bold text-accent">PT 50 </span>0023 1234 1234543 67</span>
                </div>
              </div>

              <div className="px-4 flex items-center gap-2 mt-4">
                <div className="p-3 bg-sky-100 rounded-lg">
                  <LucideBookUser className="text-primary" />
                </div>

                <div className="flex flex-col">
                  <span className="font-medium text-primary">Cargo</span>
                  <span className="text-sm">Consultor</span>
                </div>
              </div>
            </div>
          </TabsContent>
          <TabsContent value="generate-receipt">
            {isLoading ? (
              <div className="flex flex-col w-full h-64 items-center justify-center gap-2">
                <FaSpinner size={32} className="text-accent animate-spin" />
                <span className="text-sm text-center">Carregando dados para o recibo...</span>
              </div>
            ) : (
              data ? (
                <InvoicePdfGeneratorSingle
                  policyData={data}
                />
              ) : (
                <div className="p-6 text-center">
                  <p className="text-red-500">Dados da comissão não encontrados.</p>
                  <p className="text-sm text-gray-500 mt-2">Debug: data = {JSON.stringify(data)}</p>
                </div>
              )
            )}
          </TabsContent>
          <TabsContent value="upload">
            <div className="flex flex-col space-y-4 px-4">

              <div className="bg-slate-50 rounded-lg p-6 border border-dashed border-slate-300">
                {isUploading ? (
                  <div className="flex flex-col items-center justify-center py-6">
                    <FaSpinner size={32} className="text-accent animate-spin mb-4" />
                    <p className="text-sm text-slate-500">Enviando recibo...</p>
                  </div>
                ) : uploadedFile ? (
                  <div className="flex flex-col items-center justify-center py-4">
                    <div className="bg-green-100 p-3 rounded-full mb-3">
                      <svg xmlns="http://www.w3.org/2000/svg" className="h-6 w-6 text-green-600" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M5 13l4 4L19 7" />
                      </svg>
                    </div>
                    <p className="text-sm font-medium mb-1">{uploadedFile.name}</p>
                    <p className="text-xs text-slate-500 mb-3">{formatFileSize(uploadedFile.size)}</p>
                    <div className="flex space-x-2">
                      <Button
                        variant="outline"
                        size="sm"
                        onClick={() => setUploadedFile(null)}
                        className="text-red-500 hover:text-red-600"
                      >
                        Remover
                      </Button>
                      <Button
                        size="sm"
                        className="bg-primary hover:bg-blue-600"
                        onClick={handleUploadFile}
                      >
                        Enviar Recibo
                      </Button>
                    </div>
                  </div>
                ) : (
                  <div
                    {...getRootProps()}
                    className="flex flex-col items-center justify-center cursor-pointer py-6 transition-colors hover:bg-slate-100"
                  >
                    <input {...getInputProps()} />
                    <div className="p-3 bg-sky-100 rounded-full mb-3">
                      <svg xmlns="http://www.w3.org/2000/svg" className="h-6 w-6 text-primary" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12" />
                      </svg>
                    </div>
                    <p className="text-base font-medium text-primary mb-1">Clique para selecionar</p>
                    <p className="text-sm text-slate-500 text-center">ou arraste e solte aqui</p>
                    <p className="text-xs text-slate-400 mt-2">PDF, JPEG ou PNG</p>
                  </div>
                )}
              </div>

              {receipts && receipts.length > 0 && (
                <div className="mt-6 px-2">
                  <h4 className="text-sm font-medium text-primary mb-3">Recibos enviados</h4>
                  <div className="space-y-2">
                    {receipts.map((receipt) => (
                      <div key={receipt.id} className="flex items-center justify-between p-3 bg-white border rounded-lg">
                        <div className="flex items-center space-x-3">
                          <div className="p-2 bg-slate-100 rounded-md">
                            <svg xmlns="http://www.w3.org/2000/svg" className="h-5 w-5 text-primary" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                              <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                            </svg>
                          </div>
                          <div>
                            <p className="text-sm font-medium">{receipt.file_name}</p>
                            <p className="text-xs text-slate-500">
                              Enviado em {formatDatePt(receipt.created_at)}
                            </p>
                          </div>
                        </div>
                        <div className="flex space-x-2">
                          <Button
                            size="sm"
                            variant="ghost"
                            onClick={() => window.open(`${receipt.path}`, '_blank')}
                            className="h-8 px-2 text-primary"
                          >
                            <Eye />
                          </Button>
                          <Popover>
                            <PopoverTrigger asChild>
                              <Button
                                size="sm"
                                variant="ghost"
                                className="h-8 px-2 text-red-500 hover:text-red-600"
                              >
                                <Trash />
                              </Button>
                            </PopoverTrigger>
                            <PopoverContent className='flex flex-col gap-2 mr-8'>
                              <span className="text-xs">Deseja realmente apagar esse recibo?</span>
                              <Button
                                onClick={() => handleDeleteReceipt(receipt.id)}
                                disabled={loadingDeleteReceipt === receipt.id}
                                className="h-8 w-32 px-2 bg-red-500 text-white  flex items-center hover:bg-red-600 hover:text-white"
                              >
                                {loadingDeleteReceipt === receipt.id ? (
                                  <>
                                    <FaSpinner size={16} className="mr-2 animate-spin" />
                                    Apagando...
                                  </>
                                ) : (
                                  <>
                                    <Trash2 size={16} className="mr-2" /> Apagar
                                  </>
                                )}

                              </Button>
                            </PopoverContent>
                          </Popover>

                        </div>
                      </div>
                    ))}
                  </div>
                </div>
              )}
            </div>
          </TabsContent>
        </Tabs>



      </SheetContent>
    </Sheet>
  )
}