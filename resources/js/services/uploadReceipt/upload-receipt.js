import { axiosClient } from "@/lib/axios";

export async function uploadCommissionReceipt({ formData, commission_id }) {
  try {
    
    // Em um ambiente real, você enviaria o FormData para o servidor
    // e o servidor lidaria com o upload do arquivo
    
    const fileName = formData.get('file').name;
    const now = new Date().toISOString();
    
    // Simular um caminho de arquivo
    const filePath = `/uploads/${fileName}`;
    
    // For now, return a mock response since commission receipts functionality is not implemented yet
    const mockResponse = {
      id: Math.random().toString(36).substr(2, 9),
      comission_receipt: parseInt(commission_id),
      user_id: 1,
      file_name: fileName,
      path: filePath,
      bucket: "receipts",
      created_at: now,
      updated_at: now
    };
    
    return mockResponse;
  } catch (error) {
    console.error("Erro ao fazer upload de recibo:", error?.message, error?.response?.status);
    throw error;
  }
}