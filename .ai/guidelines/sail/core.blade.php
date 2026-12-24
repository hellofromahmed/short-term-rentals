# Laravel Sail

- Sail is the default way to run this application. It runs the app, MySQL, Redis and the queue worker in Docker containers.
- Start services using `vendor/bin/sail up -d` and stop them with `vendor/bin/sail stop`.
- Open the application in the browser by running `vendor/bin/sail open`.
- These checks may also run on the host: `php artisan test`, `vendor/bin/phpcs`, `vendor/bin/pint --test` and `composer audit`. Developers may also run `vendor/bin/pint` there.
- Run these through Sail: Artisan commands against the app, anything that needs MySQL or Redis, and Node or Composer installs after the first setup. Examples:
    - Run Artisan Commands: `vendor/bin/sail artisan migrate`
    - Install Composer packages: `vendor/bin/sail composer install`
    - Execute Node commands: `vendor/bin/sail npm run dev`
    - Execute PHP scripts: `vendor/bin/sail php [script]`
- View all available Sail commands by running `vendor/bin/sail` without arguments.
