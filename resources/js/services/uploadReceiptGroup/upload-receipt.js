import { axiosClient } from "@/lib/axios";

export async function uploadCommissionReceiptGroup({ formData, commission_id }) {
  try {
    
    // Em um ambiente real, você enviaria o FormData para o servidor
    // e o servidor lidaria com o upload do arquivo
    
    const fileName = formData.get('file').name;
    const now = new Date().toISOString();
    
    // Simular um caminho de arquivo
    const filePath = `/uploads/${fileName}`;
    
    // Criar o registro no db.json
    const response = await axiosClient.post('/api/mock/commission_receipts_groups', {
      comission_group: parseInt(commission_id),
      user_id: 1, // Idealmente, este seria o ID do usuário autenticado
      file_name: fileName,
      path: filePath,
      bucket: "receipts",
      created_at: now,
      updated_at: now
    });
    
    return response.data;
  } catch (error) {
    console.error("Erro ao fazer upload de recibo:", error?.message, error?.response?.status);
    throw error;
  }
}