/**
 * Achica una foto en el navegador antes de subirla: el servidor recibe hasta 2 MB por archivo y la cámara de un celular
 * suele superarlos. Al volver a dibujarla se pierden también los datos de ubicación que guarda la cámara.
 */
const LADO_MAXIMO = 1600;
const PESO_MAXIMO = 1.5 * 1024 * 1024;

export async function achicarFoto(archivo: File): Promise<File> {
    let imagen: ImageBitmap;
    try {
        imagen = await createImageBitmap(archivo);
    } catch {
        throw new Error(`«${archivo.name}» no se puede leer como imagen: usá JPG, PNG o WEBP.`);
    }
    const escala = Math.min(1, LADO_MAXIMO / Math.max(imagen.width, imagen.height));
    const lienzo = document.createElement('canvas');
    lienzo.width = Math.max(1, Math.round(imagen.width * escala));
    lienzo.height = Math.max(1, Math.round(imagen.height * escala));
    const dibujo = lienzo.getContext('2d');
    if (!dibujo) {
        throw new Error('Este navegador no puede preparar la foto.');
    }
    // Fondo blanco: JPG no tiene transparencia (un PNG recortado quedaría negro).
    dibujo.fillStyle = '#fff';
    dibujo.fillRect(0, 0, lienzo.width, lienzo.height);
    dibujo.drawImage(imagen, 0, 0, lienzo.width, lienzo.height);
    imagen.close();

    for (const calidad of [0.85, 0.7, 0.5]) {
        const blob = await new Promise<Blob | null>((listo) => lienzo.toBlob(listo, 'image/jpeg', calidad));
        if (blob && blob.size <= PESO_MAXIMO) {
            return new File([blob], archivo.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' });
        }
    }
    throw new Error(`«${archivo.name}» es demasiado pesada.`);
}
