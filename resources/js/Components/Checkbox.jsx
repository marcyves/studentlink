export default function Checkbox({ className = '', ...props }) {
    return (
        <input
            {...props}
            type="checkbox"
            className={
                'rounded-sm border-line text-rose shadow-sm focus:ring-rose ' +
                className
            }
        />
    );
}
