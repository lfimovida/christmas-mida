import { axiosClient } from "@/lib/axios";

export async function deleteCommissionGroup(groupId) {
  try {
    await axiosClient.delete(`/api/mock/commission_groups/${groupId}`);
    return true;
  } catch (error) {
    console.error(error);
    throw error;
  }
}