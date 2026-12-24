# Laravel Pint Code Formatter

- Developers (implementing or fixing): if you have modified any PHP files, you must run `vendor/bin/sail bin pint --dirty --format agent` (or `vendor/bin/pint --dirty --format agent` on the host) before finalizing changes to ensure your code matches the project's expected style.
- Check-only roles run only `vendor/bin/pint --test`. Code review, QA and security never run `pint` without `--test`, and never run `phpcbf`, because both change files.
