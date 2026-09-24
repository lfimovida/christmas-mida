import { axiosClient } from "@/lib/axios";

export async function getCommissionReceiptsGroup(commission_id) {
  try {
    // For now, return empty array since commission receipts functionality is not implemented yet
    return [];
  } catch (error) {
    console.error("Erro ao buscar recibos:", error?.message, error?.response?.status);
    throw error;
  }
}