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
		'FinancialDirector',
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
		'NationalCoordinator',
		'OperationsDirector'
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

// Quem entra nos Processos de Imobiliário (LF-1166). Espelha
// RealEstateProcess::allowedRoles() no backend — o servidor é quem decide,
// isto só decide se o cartão aparece.
export function hasRealEstateProcessesAccess(user) {
	if (!user || !user.roles) {
		return false;
	}

	const allowedRoles = [
		'RealEstateManager',
		'CEO',
		'SuperAdmin',
		'OperationsDirector',
		'FinancialDirector',
		'Consultant',
		'RealEstateAgent',
		'AdministrativeCoordinator',
		'TeamDirector',
		'JuniorDistrictDirector',
		'Coordinator',
		'NationalCoordinator',
	];

	return user.roles.some((role) => {
		const name = typeof role === 'string' ? role : role?.name;
		return allowedRoles.includes(name);
	});
}
