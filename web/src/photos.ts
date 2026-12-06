import { ApiError } from "./api";
export function fit(
  width: number,
  height: number,
  max: number,
): { width: number; height: number } {
  const scale = Math.min(1, max / Math.max(width, height));
  return {
    width: Math.max(1, Math.round(width * scale)),
    height: Math.max(1, Math.round(height * scale)),
  };
}
async function jpeg(
  image: CanvasImageSource,
  width: number,
  height: number,
  max: number,
  quality: number,
): Promise<Blob> {
  const size = fit(width, height, max);
  const canvas = document.createElement("canvas");
  canvas.width = size.width;
  canvas.height = size.height;
  const ctx = canvas.getContext("2d");
  if (!ctx) throw new ApiError(0, "photo_unreadable");
  ctx.fillStyle = "#fff";
  ctx.fillRect(0, 0, size.width, size.height);
  ctx.drawImage(image, 0, 0, size.width, size.height);
  return new Promise((resolve, reject) =>
    canvas.toBlob(
      (blob) =>
        blob ? resolve(blob) : reject(new ApiError(0, "photo_unreadable")),
      "image/jpeg",
      quality,
    ),
  );
}
export async function preparePhoto(
  file: Blob,
): Promise<{ full: Blob; thumb: Blob }> {
  const url = URL.createObjectURL(file);
  const image = new Image();
  try {
    image.src = url;
    await image.decode();
    if (!image.naturalWidth) throw Error();
    const full = await jpeg(
      image,
      image.naturalWidth,
      image.naturalHeight,
      1600,
      0.85,
    );
    const thumb = await jpeg(
      image,
      image.naturalWidth,
      image.naturalHeight,
      256,
      0.75,
    );
    if (full.size > 5 * 1024 * 1024 || thumb.size > 200 * 1024)
      throw new ApiError(0, "photoTooLarge");
    return { full, thumb };
  } catch (e) {
    if (e instanceof ApiError) throw e;
    throw new ApiError(0, "photo_unreadable");
  } finally {
    URL.revokeObjectURL(url);
  }
}
