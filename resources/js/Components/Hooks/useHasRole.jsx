import { useAuth } from './useAuth';

export const useHasRole = (role) => {
  const { user } = useAuth();

  // Check if the user has the specified role
  if (!user || !user.roles) return false;
  return user.roles.includes(role);
};
