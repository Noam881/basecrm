# Signatures document runtime and integrity operations

The optional transactional Signatures module owns this runtime. It does not depend on Marketing, Vault, a remote PDF service, AI, a signer-certificate vendor or a timestamp provider. None of those providers is implicitly enabled. Development uses fictional documents and isolated mail only.

## Rendering path

`Pdf` sends one bounded JSON request over stdin to a fresh worker process and reads one JSON response. PDF bytes/values are not shell arguments or plaintext temporary files. Uploaded PDFs are inspected with pypdf; existing page streams, fonts, images, vector graphics, CropBox, rotation and UserUnit are preserved. A transparent **vector** overlay is produced with Pango/Cairo and merged in the inverse display transform. The signed derivative is not a screenshot. The exact original bytes are separately retained in an encrypted immutable artifact.

Fields use page numbers starting at one and normalized **top-left coordinates on the displayed page**, including rotations. Pango shapes logical Unicode Hebrew, English and mixed-direction paragraphs. It uses only the two pinned bundled Noto fonts; platform font fallback is excluded. Typed signatures are plain text. Drawn signatures use `{strokes:[[[x,y],...],...]}` with at most 30 strokes and 2,000 total normalized points; legacy flat-point signatures remain readable. Every stroke has at least two points; a tap is two equal points and round caps preserve its dot. Pen lifts do not connect or erase prior ink. There is no biometric timing, SVG, HTML, external image URL or arbitrary embedded resource. Text measures both ink and line extents: missing glyphs, overflow and line breaks in single-line fields are rejected, never silently shrunk or clipped.

Supported input is a static PDF, including existing vector text, raster images and safe ordinary annotations. Encrypted/password PDFs, interactive AcroForms/Widget annotations, XFA, embedded attachments, active actions and already digitally signed PDFs are **rejected with a visible error**. Export those documents to a reviewed static PDF before uploading. The runtime does not guess form field/widget relationships or silently flatten digital signatures. These restrictions are intentional supported-format boundaries, not claims that arbitrary PDFs are normalized safely.

Limits in the worker are 20 MiB, 100 pages, 80 fields, a 30 MiB stdin envelope, 40 MiB PHP stdout budget, 25 CPU seconds and 35 seconds of wall time. Template intake currently imposes the stricter application limits (10 MiB/50 pages). PNG previews are bounded to 1,800 pixels on their longest edge. Linux additionally limits address space to 512 MiB. A malformed PDF produces a generic error; parser stderr is not logged because it can contain document strings.

## Reviewed dependencies and notices

Review date: 8 December 2026. Python 3.12 wheels are exact-version and SHA-256 locked for Linux x86_64/aarch64 and macOS arm64 in `packages/awove/signatures/tools/requirements.lock`.

| Component | Version / license | Purpose and source |
| --- | --- | --- |
| pypdf | 6.21.4, BSD-3-Clause | Inspect/clone/merge PDF objects; [official source and license](https://github.com/py-pdf/pypdf). |
| pypdfium2 / bundled PDFium | 5.15.2; BSD-3-Clause/Apache-2.0 plus bundled dependency notices | PNG preview only; [official documentation](https://pypdfium2.readthedocs.io/en/stable/) and each wheel's `dist-info/licenses`, including `BUILD_LICENSES`. Preserve **all** notices when distributing the worker image. |
| Pillow | 13.0.0, MIT-CMU plus wheel dependency notices | Encode bounded preview PNGs; [official license](https://github.com/python-pillow/Pillow/blob/main/LICENSE). |
| Pango / HarfBuzz / FriBidi | Local Pango 1.58.2; Linux image Pango 1.50.12 with Debian security updates; Pango LGPL-2.0-or-later | Maintained shaping/bidi via the stable C API; [layout direction](https://docs.gtk.org/Pango/method.Layout.set_auto_dir.html), [PangoCairo](https://docs.gtk.org/PangoCairo/func.show_layout.html), [license](https://github.com/GNOME/pango/blob/main/COPYING). Dynamic system libraries retain their distribution notices. |
| Cairo | Local 1.18.6; Linux image 1.16.0 with Debian security updates; LGPL-2.1 or MPL-1.1 | Embedded-font vector PDF overlay; [PDF surface API](https://www.cairographics.org/manual/cairo-PDF-Surfaces.html). |
| Noto Sans Hebrew / Noto Sans | SIL Open Font License 1.1; bundled, unmodified | Fonts from [Google Fonts Hebrew](https://github.com/google/fonts/tree/main/ofl/notosanshebrew) and [Noto Sans](https://github.com/google/fonts/tree/main/ofl/notosans); full OFL files accompany the fonts. Worker checks their SHA-256 before use. |
| PHP libsodium | `ext-sodium`, explicitly required by the optional module | Ed25519 detached application evidence seals using standard sodium APIs. No custom cryptography. |
| Laravel Crypt / Symfony Process | Existing locked application dependencies | Authenticated private artifact encryption / bounded argv-only child process. Framework dependencies remain unchanged. |
| ZipStream-PHP | 3.2.2, MIT; module Composer dependency | [Streaming ZIP export](https://maennchen.dev/ZipStream-PHP/guide/index.html) avoids plaintext temporary ZIP files. [Official license](https://github.com/maennchen/ZipStream-PHP/blob/77bebeb4c6c340bb3c11c843b2cffd8bbfde4d5e/LICENSE). No new npm dependencies. |

Font digests: NotoSansHebrew.ttf `7ef36a2c3593758cdb622e1bdef4f84523e92fbc3ccc667438dd80ff54c2de88`; NotoSans.ttf `bfb7bb691513f12e734dc346c03a03f784912432d7e3fa8e56efcf906fe86b3d`.

PyMuPDF is not used (AGPL/commercial licensing decision would be separate). ReportLab's documented experimental RTL and WeasyPrint's documented bidi limitation are not treated as production Hebrew support. The small direct C bindings avoid an abandoned Pango Python wrapper. They accept plain text only.

## Local checks and deployment isolation

Local development needs Pango/Cairo and Python 3.12. An isolated environment can be provisioned with:

```sh
python3.12 -m venv /private/tmp/basecrm-signatures-pdf-venv
/private/tmp/basecrm-signatures-pdf-venv/bin/pip install --require-hashes -r packages/awove/signatures/tools/requirements.lock
/private/tmp/basecrm-signatures-pdf-venv/bin/python packages/awove/signatures/tools/test_pdf_worker.py -v
```

On macOS the native libraries are supplied by `brew install pango`. Development can set `SIGNATURES_PDF_PYTHON` to the isolated Python. This local executable fallback is refused outside `local`/`testing`.

The supplied Dockerfile pins the Python base-image digest and locks Python wheels. Native Debian dependencies receive the distribution's security updates; record the built image digest and preflight output in deployment evidence. Preflight also includes the renderer source SHA-256, native versions, package versions and font digests; the request freezes this identity and refuses a changed runtime during acceptance/finalization. Rebuild, test and review dependency security updates; pin the actual deployed image digest. Do not silently switch rendering engines during an active signing request. Retain the engine/image identity used for each release and the original/each presented/final PDF bytes.

A local restricted-worker validation uses this profile:

```sh
docker build -t basecrm-signatures-pdf:20261208 packages/awove/signatures/tools
printf '{"operation":"preflight"}' | docker run --rm -i \
  --network none --read-only --cap-drop=ALL --security-opt=no-new-privileges \
  --pids-limit=32 --memory=512m --cpus=1 \
  --tmpfs /tmp:rw,noexec,nosuid,size=64m basecrm-signatures-pdf:20261208
```

Production must provision an administrator-controlled **rootless isolated worker/wrapper** with no network, application filesystem mounts, secrets, database access or elevated capabilities. Do not grant the website account access to a root Docker socket. A dedicated restricted broker/wrapper must preserve those boundaries, receive only stdin bytes, run as an unprivileged user and return only stdout. Set `SIGNATURES_PDF_COMMAND` to its JSON argv array and `SIGNATURES_PDF_SANDBOXED=true` only after that isolation is verified. For example, `["/usr/local/bin/basecrm-signatures-pdf"]` identifies an operator-provisioned wrapper; no such production wrapper is installed by this change. A true flag is an operator assertion, not an automatic sandbox attestation.

Run `php artisan signatures:pdf-preflight` as the website/queue runtime. Missing configuration, mismatched wheels, changed fonts or missing native libraries fail readiness and prevent sending. Actual isolated Linux preview/render tests must pass before activation. In-process resource limits alone are not a security sandbox for native PDF parsers.

## Private artifacts and recovery

`Artifacts` writes random `signatures/artifacts/<uuid>.enc` paths on the configured private disk. Ciphertext is a Laravel Crypt authenticated envelope, bound to artifact ID and plaintext SHA-256. Metadata stores ciphertext SHA-256, plaintext SHA-256, plaintext byte length and MIME type. Readback verifies both envelopes/digests before use. No normal Core Document file path points to these ciphertext bytes; module downloads perform authorization and decrypt in memory.

For request artifacts, `(request_id,kind,revision)` is immutable. A retry returns the prior artifact only if its plaintext bytes, size and MIME match exactly; conflicting bytes fail. Template originals can be stored before an immutable template version is created. Outer transaction rollback can leave an unreferenced **encrypted** file after a storage write; reconciliation should report such orphans for retention-aware operator review, never blindly delete retained files.

Back up **database metadata + encrypted artifact files + application encryption keys and retained previous keys**. Protect the key backup separately from ordinary document exports. A database-only restore or file-only restore is insufficient. Application-key rotation must retain decryption capability for historical immutable files (Laravel's previous-key configuration); never discard the old key while artifacts depend on it. Restoration reconciles file inventory, ciphertext digest, decryption, plaintext SHA-256 and length before allowing downloads or workflow continuation. Feature tests simulate ciphertext loss/restore and wrong-key/substitution failures; a full independent database+file recovery rehearsal is a separate release check.

## Sealing key, rotation and independent verification

`php artisan signatures:keygen /protected/external/path/seal.json --key-id=<public-version>` creates a new file without overwriting existing material. The parent directory must already be owner-only; the file is 0600 and must stay outside the application/public tree, including public symlink aliases. No private key is printed or stored in the database/repository. Configure `SIGNATURES_SEAL_KEY_PATH` and independently record/configure `SIGNATURES_SEAL_PUBLIC_FINGERPRINT` (SHA-256 of raw Ed25519 public key). Missing/wrong/over-permissive material blocks readiness.

Seals use Ed25519 over a domain-separated deterministic `base-canonical-json-v1` payload: object keys sort, list order stays, integral floats including negative zero become integers, finite JSON values only. This is a versioned PHP-compatible encoding, **not an assertion of RFC 8785 support**. Database JSON round trips preserve its verification semantics. A public key, its fingerprint, algorithm and key ID travel with exported proofs. The key ID is a rotation identifier; trust comes from separately recorded public fingerprints.

Rotate by generating a new external file and public key ID, protecting its separate backup, updating configuration and independently distributing the new fingerprint. Keep historical public keys/fingerprints for all prior acceptance and manifest proofs; `SIGNATURES_SEAL_HISTORICAL_FINGERPRINTS` holds comma-separated independently trusted historical fingerprints for finalization checks. Individual acceptance receipts bind the public verification identity used at signing; a later manifest must not replace that historical identity. Do not reinterpret a key rotation as a signer re-signing old documents. No automatic production key creation or dummy fallback exists.

An exported package contains `manifest.json`, `seal.json`, the original/presented/final document revisions and individual acceptance/evidence artifacts. Verify an unpacked copy on an independent machine with PHP 8.5 and sodium, without Laravel, private keys, a CRM account, database or network:

```sh
php verify-export.php /unpacked/export TRUSTED_CURRENT_SHA256 [TRUSTED_HISTORICAL_SHA256 ...]
```

The standalone script lives at `packages/awove/signatures/tools/verify-export.php`; the convenience command is `signatures:verify-export <directory> --fingerprint=<trusted-sha256>` (repeat for historical keys). It checks the independently trusted manifest seal, required file names/sizes/SHA-256, final document, individual acceptance seals and their referenced presented documents. A fingerprint merely copied from the package is self-asserted and does not establish trust. The package verifies application integrity; it does not certify the person's legal identity, authority, Adobe trust or an independent trusted signing time.

Optional `supplement.json` / `supplement-seal.json` contain later delivery/completion events without rewriting the immutable completion manifest. If either is supplied, both are required. The verifier checks the independent seal/pin, exact completion-manifest byte digest, request identity and strictly increasing event sequences after the manifest boundary. `php packages/awove/signatures/tools/test_export.php` runs nine standalone positive/tamper cases without Laravel or a database.

## Evidence from this implementation

Eight Python tests run against actual native rendering: Hebrew/English mixed text and niqqud; vector drawing; separated strokes and tap dots without artificial connectors; all four page rotations; nonzero CropBox and UserUnit dimensions; preserved source vectors; deterministic repeated bytes; multi-line text; missing glyph/overflow/out-of-bounds refusal; malformed/encrypted/active/interactive/signed-file refusal. The four rendered rotation proofs and the multi-stroke/dot proof were visually inspected. Tracked `tests/Fixtures/signatures/demo.pdf` is synthetic and regenerates from `tools/generate_fixture.py`.

PHP infrastructure tests exercise authenticated encrypted originals, exact-byte restore, changed/wrong-key/swapped ciphertext refusal, immutable/idempotent artifacts, protected external keys, canonical receipt round trips and independent export tampering detection. The optional actual-worker integration uses `SIGNATURES_PDF_TEST_PYTHON` explicitly; missing production dependencies are tested as visible failures, not mocked successes.

For a genuine local database+file rehearsal, `scripts/signatures-recovery-rehearsal.py capture` is synchronously invoked after the dedicated synthetic browser journey completes and before its cleanup. It dumps only `base_signatures_acceptance` on the isolated local PostgreSQL port and retains private ciphertext plus separately protected synthetic key material under `/private/tmp`. `restore <snapshot-directory>` creates only a fresh invocation-owned `base_signatures_rehearsal_<nonce>` database; it restores metadata/files/keys, reconciles plaintext digests and individual seals, exercises missing-file/wrong-key refusals, revokes every restored invitation/session/challenge and suppresses pending restored delivery before cleanup. It never writes to the source acceptance database. Keep dumps and keys out of Git; the published result contains hashes/counts only. Production recovery remains an operator procedure with independently protected real backups and explicit suspension of outgoing messages.
