export default function PrimaryButton({
    className = '',
    disabled,
    children,
    ...props
}) {
    return (
        <button
            {...props}
            className={`sl-btn${disabled ? ' opacity-25' : ''}${className ? ` ${className}` : ''}`}
            disabled={disabled}
        >
            {children}
        </button>
    );
}
