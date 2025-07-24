export async function updateCommissionGroup(groupId, updateData) {
  try {

    if (updateData.commission_ids) {
      const commissionPromises = updateData.commission_ids.map(id => 
        axiosClient.get(`/api/mock/commission_policies/${id}`)
      );
      
      const commissionsResponses = await Promise.all(commissionPromises);
      const commissions = commissionsResponses.map(response => response.data);
      
      updateData.total_amount = commissions.reduce((sum, commission) => sum + commission.total_commission, 0);
    }
    
    updateData.updated_at = new Date().toISOString();
    
    const response = await axiosClient.patch(`/api/mock/commission_groups/${groupId}`, updateData);
    return response.data;
  } catch (error) {
    console.error(error);
    throw error;
  }
}
