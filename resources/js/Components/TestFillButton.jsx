import { isLocalhost } from "@/Utils/testDataFiller";
import SecondaryButton from "@/Components/SecondaryButton";

/**
 * Test Fill Button Component
 * Only renders on localhost environment
 * 
 * @param {function} onClick - Handler function to execute when button is clicked
 * @param {boolean} disabled - Whether the button should be disabled
 * @param {string} className - Additional CSS classes
 */
export default function TestFillButton({ onClick, disabled = false, className = "" }) {
    // Only render on localhost
    if (!isLocalhost()) {
        return null;
    }

    return (
        <SecondaryButton
            type="button"
            onClick={onClick}
            disabled={disabled}
            className={className}
        >
            Preencher com teste
        </SecondaryButton>
    );
}


