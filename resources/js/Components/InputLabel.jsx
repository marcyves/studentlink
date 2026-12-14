export default function InputLabel({
    value,
    className = '',
    children,
    ...props
}) {
    return (
        <label
            {...props}
            className={
                `block text-xs font-semibold uppercase tracking-wide text-on-surface/80 ` +
                className
            }
        >
            {value ? value : children}
        </label>
    );
}
