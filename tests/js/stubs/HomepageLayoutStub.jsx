// Duplo do HomepageLayout para tests/js/homepageRoleCards.test.mjs: só passa os
// filhos, para o render da página ter apenas os cartões (sem menu nem rodapé).
export default function HomepageLayoutStub({ children }) {
    return <>{children}</>;
}
