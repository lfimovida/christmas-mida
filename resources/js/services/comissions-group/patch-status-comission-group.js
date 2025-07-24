export async function publishCommissionGroup(groupId) {
  try {
    const updateData = {
      status: "published",
      publication_date: new Date().toISOString(),
      updated_at: new Date().toISOString()
    };
    
    const response = await axiosClient.patch(`/api/mock/commission_groups/${groupId}`, updateData);
    return response.data;
  } catch (error) {
    console.error(error);
    throw error;
  }
}