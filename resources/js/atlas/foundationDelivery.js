// Fetches a frozen foundation and proves every byte before the engine may read it: the
// manifest must hash to the digest the page was given, and every blob to its own name.
// A missing or altered byte fails the whole load; nothing is regenerated in its place.

const hex = (buffer) => Array.from(new Uint8Array(buffer), (byte) => byte.toString(16).padStart(2, "0")).join("");

async function sha256(bytes) {
  return hex(await crypto.subtle.digest("SHA-256", bytes));
}

async function fetchBytes(url) {
  const response = await fetch(url, { credentials: "same-origin", headers: { Accept: "application/octet-stream, application/json" } });
  if (!response.ok) {
    throw new Error("The map's saved geography could not be loaded.");
  }
  return new Uint8Array(await response.arrayBuffer());
}

async function gunzip(bytes) {
  const stream = new Blob([bytes]).stream().pipeThrough(new DecompressionStream("gzip"));
  return new Uint8Array(await new Response(stream).arrayBuffer());
}

function corrupt() {
  return Object.assign(new Error("The map's saved geography did not arrive intact. Reload to try again."), { code: "integrity_failure" });
}

export async function loadFoundation({ manifest: digest, manifestUrl, blobsUrl }) {
  if (!globalThis.crypto?.subtle || typeof DecompressionStream !== "function") {
    throw new Error("This browser cannot verify the map's saved geography. Open it over a secure connection in a current browser.");
  }
  const [manifestBytes, bundle] = await Promise.all([fetchBytes(manifestUrl), fetchBytes(blobsUrl)]);
  if ((await sha256(manifestBytes)) !== digest) {
    throw corrupt();
  }
  const manifest = JSON.parse(new TextDecoder().decode(manifestBytes));

  const view = new DataView(bundle.buffer, bundle.byteOffset, bundle.byteLength);
  const indexLength = view.getUint32(0);
  const index = JSON.parse(new TextDecoder().decode(bundle.subarray(4, 4 + indexLength)));
  const body = 4 + indexLength;
  const blobs = new Map();
  await Promise.all(Object.entries(index).map(async ([hash, [offset, length]]) => {
    const bytes = await gunzip(bundle.subarray(body + offset, body + offset + length));
    if ((await sha256(bytes)) !== hash) {
      throw corrupt();
    }
    blobs.set(hash, bytes);
  }));

  const get = (hash) => {
    const bytes = blobs.get(hash);
    if (!bytes) {
      throw Object.assign(new Error("The map's saved geography is incomplete."), { code: "missing_buffer" });
    }
    return bytes;
  };
  return { manifest, get };
}
