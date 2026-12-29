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

# Check the package using a temporary MySQL database for the tests
verify: analyse test
