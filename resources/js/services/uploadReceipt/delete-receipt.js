import { axiosClient } from "@/lib/axios";

export async function deleteCommissionReceipt(receipt_id) {
  try {
    await axiosClient.delete(`/api/mock/commission_receipts/${receipt_id}`);
    return true;
  } catch (error) {
    console.error("Erro ao excluir recibo:", error);
    throw error;
  }
}