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

// LF-1398 — quem pode entrar em Recrutamento (lista + adicionar candidato).
// Espelha o grupo de rotas «candidatos» em routes/academy.php e os três níveis
// da AcademyCandidatePolicy; o que cada papel pode fazer lá dentro (só recrutar
// para baixo, nunca converter em formando) é decidido pelo servidor.
export function hasRecruitmentAccess(user) {
	if (!user || !user.roles) {
		return false;
	}

	const allowedRoles = [
		'CEO',
		'SuperAdmin',
		'AcademyDirector',
		'OperationsDirector',
		'NationalCoordinator',
		'Coordinator',
		'NorthCoordinator', // LF-100326
		'SouthCoordinator',
		'AdministrativeCoordinator',
		'JuniorDistrictDirector',
		'TeamDirector',
	];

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

// True only for the CEO role itself. The CEO homepage is also rendered for
// SuperAdmin and (without the financial area) for the OperationsDirector, and
// not every page reachable by the CEO lets those two in — so cards that exist
// only because "the CEO sees every area" (LF-100241) gate on this.
export function isCEO(user) {
	if (!user || !user.roles) {
		return false;
	}

	// Roles can come as an array of strings (via Inertia share) or array of objects with { name }
	return user.roles.some((role) => {
		if (typeof role === 'string') {
			return role === 'CEO';
		}
		if (role && typeof role === 'object' && 'name' in role) {
			return role.name === 'CEO';
		}
		return false;
	});
}
