export default function ScoreSlider({ id, label, hint, max, value, onChange, disabled = false }) {
    return (
        <div className="space-y-2">
            <div className="flex items-end justify-between gap-4">
                <div>
                    <label htmlFor={id} className="block text-sm font-medium text-on-surface">
                        {label}
                    </label>
                    {hint && (
                        <p className="text-xs text-on-surface/60">{hint}</p>
                    )}
                </div>
                <span className="font-display text-2xl leading-none text-on-surface">{value}/{max}</span>
            </div>
            <input
                id={id}
                type="range"
                min={0}
                max={max}
                step={1}
                value={value}
                disabled={disabled}
                onChange={(e) => onChange(Number(e.target.value))}
                className="slider-peer h-2 w-full cursor-pointer appearance-none rounded-full bg-secondary/20 accent-secondary disabled:cursor-not-allowed"
            />
        </div>
    );
}
