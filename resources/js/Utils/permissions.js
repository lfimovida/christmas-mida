// Helper function to check if user has staff management access
export function hasStaffManagementAccess(user) {
    if (!user || !user.roles) {
        return false;
    }
    
    const allowedRoles = [
        'CEO',
        'OperationsDirector', 
        'NationalCoordinator',
        'JuniorDistrictDirector',
        'TeamDirector'
    ];
    
    return user.roles.some(role => allowedRoles.includes(role.name));
}
