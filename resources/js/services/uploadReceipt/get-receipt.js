import { axiosClient } from "@/lib/axios";

export async function getCommissionReceipts(commission_id) {
  try {
    const response = await axiosClient.get(`/api/mock/commission_receipts?commission_receipts=${commission_id}`);
    return response.data;
  } catch (error) {
    console.error("Erro ao buscar recibos:", error);
    throw error;
  }
}