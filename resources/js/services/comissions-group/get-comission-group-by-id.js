import { axiosClient } from "@/lib/axios";

export async function getCommissionGroupWithDetails(groupId) {
  try {

    // For now, return null since commission groups functionality is not implemented yet
    const groupResponse = { data: null };
    const group = groupResponse.data;


    const commissionPromises = group.commission_ids.map(id => 
      axiosClient.get(`/api/mock/commission_policies/${id}`)
    );
    
    const commissionsResponses = await Promise.all(commissionPromises);
    const commissions = commissionsResponses.map(response => response.data);
    

    return {
      ...group,
      commissions
    };
    
  } catch (error) {
    console.error(error);
    throw error;
  }
}