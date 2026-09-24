import { axiosClient } from "@/lib/axios";

export async function getCommissionGroupWithDetails(groupId) {
  try {
    // Fetch commission summary with insurance totals (using web-api route for session auth)
    const response = await axiosClient.get(`/web-api/commission-summary/${groupId}`);
    const commissionData = response.data;

    // Transform the data to match the expected format
    return {
      id: commissionData.id,
      name: `Comissão ${commissionData.month}/${commissionData.year}`,
      month: commissionData.month,
      year: commissionData.year,
      status: commissionData.status,
      total_amount: commissionData.gross_commission,
      total_value: commissionData.net_amount,
      publication_date: commissionData.created_at,
      insurance_totals: commissionData.insurance_totals,
      commissions: commissionData.policies || []
    };
    
  } catch (error) {
    console.error('Error fetching commission summary:', error?.message, error?.response?.status);
    throw error;
  }
}