// nh-blog-image-prepare-v1. Client-side convenience only; server validation is mandatory.
const TYPES = new Set(['image/jpeg', 'image/png', 'image/webp']);
const SERVER_BYTES = 5 * 1024 * 1024;
const TARGET_BYTES = 3.5 * 1024 * 1024;
const SOURCE_BYTES = 25 * 1024 * 1024;

async function decode(file) {
  if (typeof createImageBitmap === 'function') {
    try {
      const bitmap = await createImageBitmap(file, {imageOrientation: 'from-image'});
      return {image: bitmap, width: bitmap.width, height: bitmap.height, close: () => bitmap.close()};
    } catch (_) { /* Older browsers or unsupported bitmap option: use <img>. */ }
  }
  const url = URL.createObjectURL(file);
  try {
    const image = new Image();
    await new Promise((resolve, reject) => {
      image.onload = resolve;
      image.onerror = reject;
      image.src = url;
    });
    return {image, width: image.naturalWidth, height: image.naturalHeight, close: () => {image.removeAttribute('src'); URL.revokeObjectURL(url);}};
  } catch (_) {
    URL.revokeObjectURL(url);
    throw new Error('Не удалось прочитать изображение. Выберите исправный файл JPG, PNG или WebP.');
  }
}
function encode(canvas, type, quality) {
  return new Promise(resolve => canvas.toBlob(resolve, type, quality));
}

export async function prepareImage(file) {
  if (!(file instanceof Blob) || !TYPES.has(file.type) || !file.size) {
    throw new Error('Поддерживаются только исправные изображения JPG, PNG и WebP.');
  }
  if (file.size > SOURCE_BYTES) throw new Error('Исходное изображение больше 25 МБ. Уменьшите его перед выбором.');
  const decoded = await decode(file);
  try {
    const {width, height} = decoded;
    if (!width || !height || width * height > 100000000) {
      throw new Error('Исходное изображение слишком большое (более 100 Мп) или повреждено.');
    }
    if (width <= 6000 && height <= 6000 && width * height <= 16000000 && file.size <= SERVER_BYTES) {
      return {file, changed: false, width, height};
    }
    // Leave headroom for the server's own metadata-free re-encoding.
    let scale = Math.min(1, 3000 / Math.max(width, height), Math.sqrt(9000000 / (width * height)));
    const canvas = document.createElement('canvas');
    try {
      const ctx = canvas.getContext('2d');
      if (!ctx) throw new Error('Браузер не смог обработать фотографию.');
      const format = file.type === 'image/jpeg' ? 'image/jpeg' : 'image/webp';
      for (let attempt = 0; attempt < 6; attempt++, scale *= .78) {
        canvas.width = Math.max(1, Math.round(width * scale));
        canvas.height = Math.max(1, Math.round(height * scale));
        ctx.imageSmoothingEnabled = true;
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(decoded.image, 0, 0, canvas.width, canvas.height);
        let blob = await encode(canvas, format, .86);
        // Browsers without WebP encoding return PNG. Keep the actual MIME/extension.
        if (blob && blob.size > TARGET_BYTES && blob.type !== 'image/png') {
          blob = await encode(canvas, blob.type, .72);
        }
        if (blob && blob.size > 0 && blob.size <= TARGET_BYTES && TYPES.has(blob.type)) {
          const ext = {'image/jpeg':'jpg', 'image/png':'png', 'image/webp':'webp'}[blob.type];
          const name = (file.name || 'photo').replace(/\.[^.]*$/, '') + '.' + ext;
          return {file: new File([blob], name, {type: blob.type, lastModified: Date.now()}), changed: true, width: canvas.width, height: canvas.height};
        }
      }
      throw new Error('Не удалось уменьшить изображение до 5 МБ. Выберите другой файл.');
    } finally { canvas.width = 0; canvas.height = 0; }
  } finally { decoded.close(); }
}

export function preparedLabel(result) {
  return `${result.width} × ${result.height} px · ${(result.file.size / 1048576).toFixed(2)} МБ`;
}
