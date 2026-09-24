import { axiosClient } from "@/lib/axios";

export async function deleteCommissionReceiptGroup(receipt_id) {
  try {
    await axiosClient.delete(`/api/mock/commission_receipts_groups/${receipt_id}`);
    return true;
  } catch (error) {
    console.error("Erro ao excluir recibo:", error?.message, error?.response?.status);
    throw error;
  }
}