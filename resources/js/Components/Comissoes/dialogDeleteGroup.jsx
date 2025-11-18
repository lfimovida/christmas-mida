import { Button } from "@/Components/ui/button";
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from "@/Components/ui/dialog";
import { Trash2 } from "lucide-react";
import { FaSpinner } from "react-icons/fa";

export function DialogDeleteGroup({ isVisibleDeleteGroup, onVisibleDeleteGroup, name, onDeleteGroup, loading}) {


  return (
    <Dialog open={isVisibleDeleteGroup} onOpenChange={onVisibleDeleteGroup}>
                <DialogContent className="sm:max-w-[500px]">
                    <DialogHeader>
                        <DialogTitle className="text-xl font-semibold text-neutral-800">
                          Deletar Agrupamento 
                        </DialogTitle>
                    </DialogHeader>

                    <div className="py-4 space-y-4">
                        <div>
                        <p>Deseja Deletar o Agrupamento {name}</p>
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
                            onClick={onDeleteGroup}
                            disabled={loading}
                        >
                            {loading ? (
                                <>
                                    <FaSpinner size={16} className="mr-2 animate-spin" />
                                    Deletando...
                                </>
                            ) : (
                                <>
                                    <Trash2 size={16} className="mr-2" /> Deletar Agrupamento
                                </>
                            )}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
  )
}