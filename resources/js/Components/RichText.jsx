export default function RichText({ html, className = '' }) {
    if (!html) {
        return null;
    }

    return (
        <div
            className={`rich-text ${className}`}
            dangerouslySetInnerHTML={{ __html: html }}
        />
    );
}
