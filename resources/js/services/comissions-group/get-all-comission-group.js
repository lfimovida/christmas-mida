import { axiosClient } from '@/lib/axios';

export async function getAllCommissionGroups({
  page = 1,
  limit = 10,
  name = '',
  status = ''
} = {}) {
  try {
    const params = new URLSearchParams();
    
    params.append('_page', page);
    params.append('_limit', limit);
    

    if (name) {
      params.append('name', name);
    }
    
    if (status) {
      params.append('status', status);
    }
    
    // For now, return empty array since commission groups functionality is not implemented yet
    const response = { data: [] };
    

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