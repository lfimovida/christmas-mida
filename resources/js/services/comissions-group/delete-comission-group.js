import { axiosClient } from "@/lib/axios";

export async function deleteCommissionGroup(groupId) {
  try {
    // For now, just return true since commission groups functionality is not implemented yet
    // await axiosClient.delete(`/api/mock/commission_groups/${groupId}`);
    return true;
  } catch (error) {
    console.error('Erro ao eliminar o grupo de comissões:', error?.message, error?.response?.status);
    throw error;
  }
}