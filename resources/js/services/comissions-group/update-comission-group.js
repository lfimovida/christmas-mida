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
    
    // For now, return the updateData since commission groups functionality is not implemented yet
    const response = { data: updateData };
    return response.data;
  } catch (error) {
    console.error('Erro ao atualizar o grupo de comissões:', error?.message, error?.response?.status);
    throw error;
  }
}
