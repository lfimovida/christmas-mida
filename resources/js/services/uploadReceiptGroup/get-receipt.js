import { axiosClient } from "@/lib/axios";

export async function getCommissionReceiptsGroup(commission_id) {
  try {
    const response = await axiosClient.get(`/api/mock/commission_receipts_groups?commission_group=${commission_id}`);
    return response.data;
  } catch (error) {
    console.error("Erro ao buscar recibos:", error);
    throw error;
  }
}