import ReactMarkdown from "react-markdown";

export default function VolumeDescription({ children }) {
    return (
        <ReactMarkdown allowedElements={["em", "strong", "br"]} unwrapDisallowed skipHtml>
            {children || ""}
        </ReactMarkdown>
    );
}
