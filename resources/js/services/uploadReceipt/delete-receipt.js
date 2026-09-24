import { axiosClient } from "@/lib/axios";

export async function deleteCommissionReceipt(receipt_id) {
  try {
    // For now, just return true since commission receipts functionality is not implemented yet
    // await axiosClient.delete(`/api/mock/commission_receipts/${receipt_id}`);
    return true;
  } catch (error) {
    console.error("Erro ao excluir recibo:", error?.message, error?.response?.status);
    throw error;
  }
}