# Independent cpanel money re-check: `64b4f58`

The round-5 blocker is closed. I reran the original staff-panel probe on SQLite 3.45.2 and PostgreSQL 17.12. On both, an unreadable receipt with a valid upload-time SHA-256 left the Rp150,000 order pending, the proof pending, and the successful capture total at Rp0. I found no new wrong-money outcome in the affected paths.

| Additional staff workflow | Observed on both databases |
| --- | --- |
| Re-encode the uploaded JPEG | Proof approval refused the new bytes and preserved the original digest. Neither the mutation reference nor the file was claimed. Staff could still mark the order paid against the bank statement using that reference: one Rp150,000 capture, one reference claim, no file claim. Trying proof approval afterward did not approve the image or add a capture. |
| Move the file without changing its bytes | Approval refused the stale path. After updating the proof's path to the moved file, approval accepted the original digest. Repeating approval left one Rp150,000 capture. |
| Empty the file, then restore the original bytes | The empty file left no claim or capture. Restoring the original allowed the same reference to work, exactly once. |
| Run the upgrade backfill | Unreadable, previously unhashed approved evidence stayed unhashed and was logged. Once readable, rerunning the backfill reserved its actual digest and prevented another order from using it. Readable legacy pending proofs lacking a digest were also covered. |

Verification: **33/33 tests, 196 assertions per database**. This comprises the unchanged round-5 probe, the 29-case `BankMutationReuseTest`, and three additional Livewire cases in `cpanel-evidence/RoundSixReceiptTest.php`. PostgreSQL used `127.0.0.1:54329/oceanmall_candidate_phpunit`, isolated schema `w4_astra_r6_64b4f58`, and transaction-only fixture variants. These are local ledger checks, not checks of funds at a bank. No tracked file changed; the pre-existing untracked `.audit/` was untouched.

ACCEPT
