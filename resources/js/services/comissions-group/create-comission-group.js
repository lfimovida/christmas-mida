import { axiosClient } from "@/lib/axios";

export async function createCommissionGroup(groupData) {
  try {

    let totalAmount = 0;
    
    if (groupData.commission_ids && groupData.commission_ids.length > 0) {
      const commissionPromises = groupData.commission_ids.map(id => 
        axiosClient.get(`/api/mock/commission_policies/${id}`)
      );
      
      const commissionsResponses = await Promise.all(commissionPromises);
      const commissions = commissionsResponses.map(response => response.data);
      
      totalAmount = commissions.reduce((sum, commission) => sum + commission.total_commission, 0);
    }
    
    const now = new Date().toISOString();
    
    const newGroup = {
      ...groupData,
      total_amount: totalAmount,
      status: "pending-receipt",
      publication_date: now,
      created_at: now,
      updated_at: now
    };
    
    const response = await axiosClient.post('/api/mock/commission_groups', newGroup);
    return response.data;
  } catch (error) {
    console.error(error);
    throw error;
  }
}