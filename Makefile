.PHONY: validate test publish check

PYTHON ?= python3
SSOT_SRC := /home/tom/github/wellmanifest/project-ssot/src
PLESK_CHECK := /home/tom/github/wellmanifest/plesk/tools/check_projects.py

validate:
	@if [ -d "$(SSOT_SRC)" ]; then \
		PYTHONPATH="$(SSOT_SRC)" $(PYTHON) -m project_ssot validate ssot/project.ssot.json; \
	else \
		$(PYTHON) -c "import json; json.load(open('ssot/project.ssot.json')); print('ssot json ok')"; \
	fi
	@for f in app/lib/*.php app/public/*.php; do php -l "$$f"; done
	@$(PYTHON) "$(PLESK_CHECK)" --projects infra/deploy --offline

test: validate
	@php tests/test_pay.php

publish: test
	@bash deploy/publish-plesk.sh

check:
	@wellman check --root .
	@$(PYTHON) "$(PLESK_CHECK)" --projects infra/deploy --origin-ip 217.160.250.222
