import { axiosClient } from '@/lib/axios';


export async function getAllComissions({
  page = 1,
  limit = 5,
  status = '',
  policyNumber = ''
} = {}) {
  try {
    const params = new URLSearchParams();
    
    params.append('_page', page);
    params.append('_limit', limit);
    

    if (status) {
      params.append('status', status);
    }
    
    if (policyNumber) {
      params.append('policy_number_like', policyNumber);
    }
    
    const response = await axiosClient.get(`/api/mock/commission_policies?${params.toString()}`);
    
    // Extrair o total de itens do cabeçalho - JSON Server fornece automaticamente
    const totalCount = parseInt(response.headers['x-total-count'] || '0', 10);
    
    return {
      data: response.data,
      pagination: {
        total: totalCount,
        totalPages: Math.ceil(totalCount / limit),
        currentPage: parseInt(page),
        limit: parseInt(limit)
      }
    };

  } catch (error) {
    console.log(error);
    throw error;
  }
}