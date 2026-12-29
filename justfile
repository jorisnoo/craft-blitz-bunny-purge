# List available recipes
default:
    @just --list

# Install dependencies
install:
    composer install

# Update dependencies
update:
    composer update

# Run static analysis
analyse:
    vendor/bin/phpstan analyse --memory-limit=1G --no-progress

# Run tests
test:
    bash scripts/with-test-mysql.sh vendor/bin/pest

# Run the checks GitHub runs, with the installed dependencies
verify: analyse test
    composer validate --no-check-publish --no-plugins
    composer audit --no-plugins
