import { axiosClient } from "@/lib/axios";

export async function createCommissionGroup(groupData) {
  try {
    // For now, return a mock response since commission groups functionality is not implemented yet
    const now = new Date().toISOString();
    
    const newGroup = {
      id: Math.random().toString(36).substr(2, 9),
      ...groupData,
      total_amount: groupData.total_value || 0,
      status: "pending-receipt",
      publication_date: now,
      created_at: now,
      updated_at: now
    };
    
    return newGroup;
  } catch (error) {
    console.error('Erro ao criar o grupo de comissões:', error?.message, error?.response?.status);
    throw error;
  }
}