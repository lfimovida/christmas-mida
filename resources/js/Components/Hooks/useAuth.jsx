// src/hooks/useAuth.jsx
import { usePage } from '@inertiajs/react';

export const useAuth = () => {
  // Access the auth prop shared via Inertia
  const { auth } = usePage().props;

  // Return the user object, roles, and permissions
  return auth;
};
