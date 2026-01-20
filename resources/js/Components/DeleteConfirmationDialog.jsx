import { Button } from "@/Components/ui/button";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle, DialogDescription } from "@/Components/ui/dialog";
import { AlertTriangle, Trash2 } from "lucide-react";
import { FaSpinner } from "react-icons/fa";

export default function DeleteConfirmationDialog({
    isOpen,
    onClose,
    onConfirm,
    title = "Confirmar Eliminação",
    description,
    itemName,
    itemType = "item",
    loading = false,
    confirmText = "Eliminar Permanentemente",
    cancelText = "Cancelar",
}) {
    const defaultDescription = `Esta ação irá eliminar permanentemente ${itemName ? `"${itemName}"` : `este ${itemType}`} e todos os dados associados (documentos, histórico de estados, notas, etc.). Esta ação não pode ser desfeita.`;

    return (
        <Dialog open={isOpen} onOpenChange={onClose}>
            <DialogContent className="sm:max-w-[500px]">
                <DialogHeader>
                    <div className="flex items-center gap-3">
                        <div className="flex-shrink-0 w-10 h-10 rounded-full bg-red-100 dark:bg-red-900/20 flex items-center justify-center">
                            <AlertTriangle className="h-5 w-5 text-red-600 dark:text-red-400" />
                        </div>
                        <DialogTitle className="text-xl font-semibold text-red-600 dark:text-red-400">
                            {title}
                        </DialogTitle>
                    </div>
                </DialogHeader>

                <div className="py-4">
                    <DialogDescription className="text-base text-gray-700 dark:text-gray-300">
                        {description || defaultDescription}
                    </DialogDescription>
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={onClose}
                        disabled={loading}
                    >
                        {cancelText}
                    </Button>
                    <Button
                        type="button"
                        className="bg-red-600 hover:bg-red-700 text-white"
                        onClick={onConfirm}
                        disabled={loading}
                    >
                        {loading ? (
                            <>
                                <FaSpinner size={16} className="mr-2 animate-spin" />
                                A processar...
                            </>
                        ) : (
                            <>
                                <Trash2 size={16} className="mr-2" />
                                {confirmText}
                            </>
                        )}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}


