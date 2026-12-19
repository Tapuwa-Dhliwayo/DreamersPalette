// Laravel's only route into the atlas engine for foundations: build a manifest and its
// blobs, or render a realm preview. One world per process. Directories come from Laravel's
// arguments only; nothing read from stdin or a manifest names a path. See
// docs/atlas/FOUNDATION_CONTRACT.md and docs/atlas/COORDINATION.md.
//
//   node foundation.mjs build  --store <dir> --staging <dir>   < {definition, state}
//   node foundation.mjs render --store <dir> --staging <dir>   < {manifest, realm, width, height}
//
// Success: exit 0, one JSON line on stdout. Failure: exit 2, {"error": {code, message}}.
import { createHash } from "node:crypto";
import { existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from "node:fs";
import { join } from "node:path";
import { crc32, deflateSync, gunzipSync, gzipSync } from "node:zlib";

const ENGINE = [
  "core", "worldFormat", "worldRules", "canonicalAnchors", "world", "generator", "generator.climate",
  "generator.landmass", "generator.islands", "generator.grid", "geography", "generator.world", "simulation",
  "stateSchema", "kind.multiRealm", "renderer.raster", "validator", "foundation",
];
const DIGEST = /^[0-9a-f]{64}$/;
const MAX_PREVIEW = 4096;

class AdapterError extends Error {
  constructor(code, message) {
    super(message);
    this.code = code;
  }
}

const sha256 = (bytes) => createHash("sha256").update(bytes).digest("hex");
const sharded = (root, hash, ext) => join(root, hash.slice(0, 2), `${hash}.${ext}`);

function options(argv) {
  const [command, ...rest] = argv;
  const flags = {};
  for (let i = 0; i < rest.length; i += 2) {
    flags[rest[i]] = rest[i + 1];
  }
  if (!["build", "render"].includes(command) || !flags["--store"] || !flags["--staging"]) {
    throw new AdapterError("invalid_request", "Usage: foundation.mjs build|render --store <dir> --staging <dir>");
  }
  return { command, store: flags["--store"], staging: flags["--staging"] };
}

/** The blob store as the engine sees it: put stages new bytes, get returns verified bytes. */
function blobAccess(store, staging) {
  const staged = [];
  const known = new Map();

  const put = (view) => {
    if (!(view instanceof Uint8Array)) {
      throw new AdapterError("invalid_buffer", "put expects a Uint8Array view.");
    }
    const bytes = Buffer.from(view.buffer, view.byteOffset, view.byteLength);
    const hash = sha256(bytes);
    if (known.has(hash)) {
      return hash;
    }
    const inStore = existsSync(sharded(join(store, "blobs"), hash, "gz"));
    let stored = 0;
    if (!inStore) {
      const file = join(staging, `${hash}.gz`);
      const packed = gzipSync(bytes, { level: 6 });
      writeFileSync(file, packed, { flag: "wx" });
      staged.push(file);
      stored = packed.length;
    }
    known.set(hash, { hash, bytes: bytes.length, stored, staged: !inStore });
    return hash;
  };

  const get = (hash) => {
    if (typeof hash !== "string" || !DIGEST.test(hash)) {
      throw new AdapterError("invalid_buffer", "A blob reference is not a SHA-256 digest.");
    }
    const file = [join(staging, `${hash}.gz`), sharded(join(store, "blobs"), hash, "gz")].find(existsSync);
    if (!file) {
      throw new AdapterError("missing_buffer", `Blob ${hash} is not in the store.`);
    }
    const bytes = gunzipSync(readFileSync(file));
    if (sha256(bytes) !== hash) {
      throw new AdapterError("integrity_failure", `Blob ${hash} does not match its digest.`);
    }
    return bytes;
  };

  const inventory = () => [...known.values()].map(({ hash, bytes, stored, staged: isNew }) => ({ hash, bytes, stored, staged: isNew }));

  return { put, get, inventory, staged };
}

function readManifest(store, staging, hash) {
  if (typeof hash !== "string" || !DIGEST.test(hash)) {
    throw new AdapterError("invalid_request", "manifest must be a SHA-256 digest.");
  }
  const file = [join(staging, `${hash}.json`), sharded(join(store, "manifests"), hash, "json")].find(existsSync);
  if (!file) {
    throw new AdapterError("missing_buffer", `Manifest ${hash} is not in the store.`);
  }
  const text = readFileSync(file);
  if (sha256(text) !== hash) {
    throw new AdapterError("integrity_failure", `Manifest ${hash} does not match its digest.`);
  }
  return JSON.parse(text.toString("utf8"));
}

/** PHP loses empty objects; restore them the way surface.mjs and atlas-editor.jsx do. */
function normaliseState(state) {
  if (!state) {
    return null;
  }
  for (const key of ["gen", "params", "locks", "anchorsOverride", "layers", "edits"]) {
    if (Array.isArray(state[key])) {
      state[key] = {};
    }
  }
  for (const section of [state.gen, state.params, state.anchorsOverride]) {
    for (const [id, entry] of Object.entries(section || {})) {
      if (Array.isArray(entry)) {
        section[id] = {};
      }
    }
  }
  return state;
}

function png(width, height, rgba) {
  const stride = width * 4;
  const raw = Buffer.alloc((stride + 1) * height);
  for (let y = 0; y < height; y++) {
    raw[y * (stride + 1)] = 0;
    Buffer.from(rgba.buffer, rgba.byteOffset + y * stride, stride).copy(raw, y * (stride + 1) + 1);
  }
  const chunk = (type, data) => {
    const length = Buffer.alloc(4);
    length.writeUInt32BE(data.length);
    const body = Buffer.concat([Buffer.from(type, "ascii"), data]);
    const crc = Buffer.alloc(4);
    crc.writeUInt32BE(crc32(body) >>> 0);
    return Buffer.concat([length, body, crc]);
  };
  const header = Buffer.alloc(13);
  header.writeUInt32BE(width, 0);
  header.writeUInt32BE(height, 4);
  header[8] = 8; // bit depth
  header[9] = 6; // RGBA
  return Buffer.concat([
    Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]),
    chunk("IHDR", header),
    chunk("IDAT", deflateSync(raw, { level: 9 })),
    chunk("IEND", Buffer.alloc(0)),
  ]);
}

async function loadEngine() {
  globalThis.window = globalThis;
  for (const module of ENGINE) {
    await import(new URL(`../../js/atlas/engine/${module}.js`, import.meta.url));
  }
  if (!globalThis.A9?.foundation) {
    throw new AdapterError("unsupported_version", "This engine build has no foundation module.");
  }
}

async function build({ store, staging }, request, blobs) {
  if (!request.definition || typeof request.definition !== "object") {
    throw new AdapterError("invalid_request", "build needs a definition.");
  }
  A9.openWorld(request.definition);
  const manifest = await A9.foundation.build(request.definition, normaliseState(request.state), { put: blobs.put });
  const text = A9.foundation.canonical(manifest);
  const hash = sha256(Buffer.from(text, "utf8"));
  if (!existsSync(sharded(join(store, "manifests"), hash, "json"))) {
    const file = join(staging, `${hash}.json`);
    writeFileSync(file, text, { encoding: "utf8", flag: "wx" });
    blobs.staged.push(file);
  }
  return { manifest: hash, blobs: blobs.inventory() };
}

async function render({ store, staging }, request, blobs) {
  const { realm, width, height } = request;
  if (typeof realm !== "string" || ![width, height].every((n) => Number.isInteger(n) && n > 0 && n <= MAX_PREVIEW)) {
    throw new AdapterError("invalid_request", "render needs a realm and whole-pixel dimensions.");
  }
  const manifest = readManifest(store, staging, request.manifest);
  A9.openWorld(manifest.definition);
  const image = await A9.foundation.render(manifest, { get: blobs.get, realm, width, height });
  if (image.width !== width || image.height !== height || image.rgba.length !== width * height * 4) {
    throw new AdapterError("invalid_buffer", "The engine returned an image of the wrong size.");
  }
  const file = join(staging, `${request.manifest}-${realm}-${width}x${height}.png`);
  const bytes = png(width, height, image.rgba);
  writeFileSync(file, bytes);
  blobs.staged.push(file);
  return { png: file.slice(staging.length + 1), bytes: bytes.length };
}

let blobs = null;
try {
  const args = options(process.argv.slice(2));
  mkdirSync(args.staging, { recursive: true });
  let request;
  try {
    request = JSON.parse(readFileSync(0, "utf8"));
  } catch {
    throw new AdapterError("invalid_request", "stdin is not JSON.");
  }
  blobs = blobAccess(args.store, args.staging);
  await loadEngine();
  const result = args.command === "build" ? await build(args, request, blobs) : await render(args, request, blobs);
  process.stdout.write(JSON.stringify(result) + "\n");
} catch (error) {
  for (const file of blobs?.staged ?? []) {
    rmSync(file, { force: true });
  }
  const code = error.code && !String(error.code).startsWith("ERR_") && !/^E[A-Z]+$/.test(error.code) ? error.code : "adapter_failure";
  process.stdout.write(JSON.stringify({ error: { code, message: error.message } }) + "\n");
  process.exitCode = 2;
}
