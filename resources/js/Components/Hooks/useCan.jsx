import { useAuth } from './useAuth';

export const useCan = (permission) => {
  const { user } = useAuth();

  // Check if the user has the specified permission
  if (!user || !user.permissions) return false;
  return user.permissions.includes(permission);
};
