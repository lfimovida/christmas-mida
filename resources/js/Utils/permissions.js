// Helper function to check if user has staff management access
export function hasStaffManagementAccess(user) {
	if (!user || !user.roles) {
		return false;
	}
	
	const allowedRoles = [
		'CEO',
		'OperationsDirector', 
		'NationalCoordinator',
		'AdministrativeCoordinator',
		'TeamDirector',
		'JuniorDistrictDirector',
	];
	
	// Roles can come as an array of strings (via Inertia share) or array of objects with { name }
	return user.roles.some((role) => {
		if (typeof role === 'string') {
			return allowedRoles.includes(role);
		}
		if (role && typeof role === 'object' && 'name' in role) {
			return allowedRoles.includes(role.name);
		}
		return false;
	});
}

// Helper function to check if user has news management access
export function hasNewsManagementAccess(user) {
	if (!user || !user.roles) {
		return false;
	}
	
	const allowedRoles = [
		'CEO',
		'SuperAdmin',
		'OperationsDirector',
		'MarketingDirector'
	];
	
	// Roles can come as an array of strings (via Inertia share) or array of objects with { name }
	return user.roles.some((role) => {
		if (typeof role === 'string') {
			return allowedRoles.includes(role);
		}
		if (role && typeof role === 'object' && 'name' in role) {
			return allowedRoles.includes(role.name);
		}
		return false;
	});
}

// Helper function to check if user has documents/vouchers management access
export function hasDocumentsManagementAccess(user) {
	if (!user || !user.roles) {
		return false;
	}
	
	const allowedRoles = [
		'CEO',
		'SuperAdmin',
		'OperationsDirector',
		'AdministrativeCoordinator',
		'MarketingDirector', // Can manage documents
		'FinancialDirector' // Can manage vouchers
	];
	
	// Roles can come as an array of strings (via Inertia share) or array of objects with { name }
	return user.roles.some((role) => {
		if (typeof role === 'string') {
			return allowedRoles.includes(role);
		}
		if (role && typeof role === 'object' && 'name' in role) {
			return allowedRoles.includes(role.name);
		}
		return false;
	});
}

// Helper function to check if user has housing management access
export function hasHousingManagementAccess(user) {
	if (!user || !user.roles) {
		return false;
	}
	
	const allowedRoles = [
		'RealEstateManager',
		'RealEstateAgent',
		'CEO',
		'SuperAdmin',
		'AdministrativeCoordinator',
		'MarketingDirector',
		'Coordinator',
		'NationalCoordinator'
	];
	
	// Roles can come as an array of strings (via Inertia share) or array of objects with { name }
	return user.roles.some((role) => {
		if (typeof role === 'string') {
			return allowedRoles.includes(role);
		}
		if (role && typeof role === 'object' && 'name' in role) {
			return allowedRoles.includes(role.name);
		}
		return false;
	});
}
