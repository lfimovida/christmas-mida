import CoordinatorHomepage from "./Coordinator";

export default function NationalCoordinatorHomepage({ auth, userRole }) {
    // LF-1503 — sem «Área Administrativa» (onde o cartão vive para os outros
    // papéis), o «Rever Propostas» do Nacional fica ao lado das «Comissões».
    return <CoordinatorHomepage auth={auth} userRole={userRole} withReviewProposals />;
}
