// Duplo do ResponsibilityButton para tests/js/homepageRoleCards.test.mjs: todas
// as áreas da página inicial abertas (a real só abre a que o utilizador clicou),
// para o render estático ver TODOS os cartões que o papel tem.
export default function ResponsibilityButtonStub({ Responsibility, user, userRole }) {
    return <Responsibility isOpen user={user} userRole={userRole} />;
}
