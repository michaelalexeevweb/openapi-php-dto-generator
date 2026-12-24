.PHONY: test phpstan cs check fix golden golden-check differential help

help: ## Show this help
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | sort | awk 'BEGIN {FS = ":.*?## "}; {printf "\033[36m%-15s\033[0m %s\n", $$1, $$2}'

test: ## Run tests
	vendor/bin/phpunit

phpstan: ## Run phpstan
	vendor/bin/phpstan analyse --configuration=phpstan.neon.dist --memory-limit=1G

cs: ## Run php-cs-fixer (dry-run) and phpcs
	vendor/bin/php-cs-fixer fix --dry-run --diff
	vendor/bin/phpcs

GOLDEN_MODES := runtime symfony laravel laravel-data yii3
GOLDEN_SHARED := testEveryExampleInTheCorpusValidatesAgainstItsOwnSchema|testEveryModeWithoutTheRuntimeInterfaceEmitsTheSameEnum

# One phpunit per mode in parallel (each writes only its own output-golden-<mode>* directory), then the two
# tests that read every mode's output, alone. The test FILE, not `--filter GoldenCorpus`: that also matches
# the tests generated into the output directories.
define golden_run
	@fail=0; pids=""; \
	for mode in $(GOLDEN_MODES); do \
		$(1) vendor/bin/phpunit tests/Golden/GoldenCorpusTest.php --filter "[ \"]$$mode mode\"" > .phpunit.cache/golden-$$mode.log 2>&1 & pids="$$pids $$!"; \
	done; \
	for pid in $$pids; do wait $$pid || fail=1; done; \
	$(1) vendor/bin/phpunit tests/Golden/GoldenCorpusTest.php --filter '$(GOLDEN_SHARED)' > .phpunit.cache/golden-shared.log 2>&1 || fail=1; \
	for mode in $(GOLDEN_MODES) shared; do printf '%-13s ' $$mode; grep -E '^(OK|Tests:|FAILURES!|ERRORS!)' .phpunit.cache/golden-$$mode.log | tr '\n' ' '; echo; done; \
	exit $$fail
endef

golden: ## Rewrite the golden corpus snapshots from the current output, one process per mode (review the diff!)
	@mkdir -p .phpunit.cache
	$(call golden_run,UPDATE_GOLDEN_CORPUS=1)

golden-check: ## Compare the output with the golden corpus snapshots, one process per mode
	@mkdir -p .phpunit.cache
	$(call golden_run,)

# The release gate, not part of `make test`: this checkout against a release on a seeded fuzz corpus, generator
# output and runtime verdicts both, plus copies of the two versions mixed. Every difference must be reviewed
# in tests/Differential/allowed.php. DIFFERENTIAL_DOCUMENTS=500 widens it (default 200).
differential: ## Compare this checkout with a release: make differential BASE=<tag> (default: latest tag)
	php tests/Differential/run.php $(if $(BASE),--base=$(BASE))

check: test phpstan cs ## Run all checks (tests, phpstan, cs)

fix: ## Run auto-fixes (php-cs-fixer and phpcbf)
	vendor/bin/php-cs-fixer fix
	vendor/bin/phpcbf
