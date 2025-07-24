import { axiosClient } from "@/lib/axios";

export async function getCommissionGroupWithDetails(groupId) {
  try {

    const groupResponse = await axiosClient.get(`/api/mock/commission_groups/${groupId}`);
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