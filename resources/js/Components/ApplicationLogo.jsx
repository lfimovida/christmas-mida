// Default: black logo, suitable for white/light backgrounds (RGPD consent
// page, docs upload page, etc.). Pass `variant="white"` for dark backgrounds.
export default function ApplicationLogo({ variant = "black", alt = "Grupo L&F", ...props }) {
    const src = variant === "white" ? "/img/logo-white.svg" : "/img/logo-black.svg";
    return <img src={src} alt={alt} {...props} />;
}
