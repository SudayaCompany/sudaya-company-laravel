import qrcode from "qrcode-generator";
import { useMemo } from "react";

/** QR sebagai SVG (hitam di atas putih, tajam saat dicetak), tanpa layanan pihak ketiga. */
export function QrCode({ value, label, className = "size-44 print:size-[5.5cm]" }: { value: string; label: string; className?: string }) {
  const { size, path } = useMemo(() => {
    const qr = qrcode(0, "M");
    qr.addData(value);
    qr.make();
    const count = qr.getModuleCount();
    let d = "";
    for (let row = 0; row < count; row++) {
      for (let col = 0; col < count; col++) if (qr.isDark(row, col)) d += `M${col},${row}h1v1h-1z`;
    }
    return { size: count, path: d };
  }, [value]);
  const quiet = 3;
  const box = size + quiet * 2;
  return (
    <svg viewBox={`${-quiet} ${-quiet} ${box} ${box}`} role="img" aria-label={label} shapeRendering="crispEdges" className={className}>
      <rect x={-quiet} y={-quiet} width={box} height={box} fill="white" />
      <path d={path} fill="black" />
    </svg>
  );
}
