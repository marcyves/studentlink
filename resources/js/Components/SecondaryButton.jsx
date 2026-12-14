export default function SecondaryButton({
    type = 'button',
    className = '',
    disabled,
    children,
    ...props
}) {
    return (
        <button
            {...props}
            type={type}
            className={`sl-btn-secondary ${disabled && 'opacity-25'} ` + className}
            disabled={disabled}
        >
            {children}
        </button>
    );
}
