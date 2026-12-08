#!/usr/bin/env python3
"""Fail closed on unsafe workflow references and permissions."""

import pathlib
import argparse
import hashlib
import re
import sys

import yaml

ROOT = pathlib.Path(__file__).resolve().parent.parent
LOCAL_WORKFLOWS = {
    './.github/workflows/' + name + '.yml' for name in (
        'tests', 'static-analysis', 'code-style', 'docs', 'tests-nightly',
        'compatibility', 'workers', 'security', 'split',
        'codeql', 'zizmor', 'secret-scan',
    )
}
SELF_WORKFLOWS = {'$' + name[1:] for name in LOCAL_WORKFLOWS}
WRITE_PERMISSIONS = {
    ('codeql.yml', 'analyze'): {'security-events'},
    ('release.yml', 'codeql'): {'security-events'},
    ('docs-deploy.yml', 'deploy'): {'pages', 'id-token'},
    ('release.yml', 'release'): {'contents'},
    ('pr-check.yml', 'size'): {'pull-requests'},
}
EXTERNAL = re.compile(r'^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*@[0-9a-f]{40}$')
# Exact workflow snapshots are the review boundary, not a shell-safety proof.
# Any change to a snapshot requires reviewing the complete workflow and updating
# its digest. Changes to this checker or its digests themselves require trusted
# review enforced outside this checker (for example, repository rules/CODEOWNERS).
# Pin and permissions checks still apply to every snapshot.
REVIEWED_WORKFLOWS = {
    'bench.yml': 'c1bd1268656c7017c39a5114dc3d2c71e1de6fc8bbe97cf149baa3284d3acf00',
    'code-style.yml': 'a2fb7e2cf182fc3258e538ece55a8d1f67499bf6dbac1cc2e4a1b41203b34e16',
    'codeql.yml': 'b7881b273900bb77a2ff8408e289fa56d91db55fd6d4f6bd7d9636eba1ced119',
    'compatibility.yml': 'd827c06e8231b3bdcd2e64b38e9afecd5c8d42826cb1378c24ff42dcaa63b921',
    'docs-deploy.yml': '15efe0198116c95ea5205fc336f8eef90139efc68e157b00d1259c1dece6d5bf',
    'docs.yml': '4ae6826bdb0d02c9df13a82b4865c85bc21811b0f296412c8f02018422ba22d6',
    'pr-check.yml': '23625feba2ba1d75d5f2babd9fde39ca0d275f126ce68ada9ce26ad2d6c5c463',
    'release.yml': '99638c1aad69ae7e396ac71ddd5ca70a3f6b2af27c2b6974d226512faf7d8500',
    'release-setup-probe.yml': '8786c2fc34a1e241e6f053e65361dfb5d4019d9769aa795d3adb8216dad6b6c2',
    'secret-scan.yml': '405d61d500751cb018bdb433d19fda6ef804ebce4f01e4052c1975646fd0c2b3',
    'security.yml': 'b36cae65530e421a38bf49db7749276b69ed9a244a3416b05d7e973416ba3be9',
    'split.yml': '726b6360ba6304b23b31c15cd0267288ee3ec4cee02de4a7f91cccc29ff55ea5',
    'static-analysis.yml': '58bd2ffb16ed9641a1c11ac7af5d0c62da61e4a4a6fe93824912fcd734c81668',
    'tests-nightly.yml': '36427bfa0b7cc684caa09b0e0541e751b452a028e0174dfbd13336cbec2030a7',
    'tests.yml': 'e1b5be179f42e9ca960aa30924158d6ef42403bb61b88cc0c70b462f898294a9',
    'workers.yml': '728fe39cc19883a7d97dc5ec927f61f41a1f69a7ba09be75623e9102926287f4',
    'zizmor.yml': '8ff0493fa73450bedaf12224a0824143f9e1efcc308bd19d10d11f8f98ec0d57',
}
# Set each digest only after independent review of the exact package workflow.
# Until then these required workflows deliberately fail closed.
REVIEWED_PACKAGE_WORKFLOWS = {
    'packages/core/.github/workflows/provenance.yml': '168075f4a2979dfdf28fcc8054e12db7cd9b510d05193fc3a227bfec5eca2615',
    'packages/core/.github/workflows/attestation-setup.yml': '391d114c659e92b0abe3f99a6f266f4f842bfb642f01d26fb5b5e0a7dd5768f8',
}
PACKAGE_WRITE_PERMISSIONS = {
    ('packages/core/.github/workflows/provenance.yml', 'provenance'): {'id-token', 'attestations'},
    ('packages/core/.github/workflows/provenance.yml', 'relay-final-artifacts'): {'id-token', 'attestations'},
    ('packages/core/.github/workflows/attestation-setup.yml', 'probe'): {'id-token', 'attestations'},
}
UNTRUSTED = re.compile(r'\$\{\{.*?(?:\bgithub\b|\binputs\b|\benv\b)', re.I | re.S)
# Only these action inputs are known to consume the value as data, not script.
DATA_INPUTS = {
    ('softprops/action-gh-release', 'name'),
    ('softprops/action-gh-release', 'prerelease'),
    ('actions/upload-artifact', 'name'),
    ('symplify/monorepo-split-github-action', 'tag'),
}
SHELL_ENV = {'BASH_ENV', 'ENV', 'SHELLOPTS', 'BASHOPTS', 'CDPATH', 'GLOBIGNORE', 'IFS'}

# Reviewed scripts with quoted untrusted data. Any change requires a fresh review;
# this is deliberately not a general-purpose shell or data-flow analyzer.
REVIEWED_RUNS = {
    ('compatibility.yml', 'compare', '103f19fdbdfbff709f6df45dc4acdb2f71d6fa98a3b848c891d5ca1ea8e10f5a'): {'LABELS'},
    ('release.yml', 'validate', '11304bf0fcbccfddb7306b4af5beaa5f8d1d0e2130781ad755a5f4792be09680'): {'TAG', 'TAGGED_SHA'},
    ('release.yml', 'validate', 'b630d6f8922cfa92d2d800e473ba4b233a18d2f895e99d275b9e06680fe5d80c'): {'TAGGED_SHA'},
    ('release.yml', 'validate', '5913c5f5011094899d980d03e64ee6179f91653ab30c3da98f9bd3bba0af9421'): {'TAG', 'TAGGED_SHA'},
    # Full workflow reviewed at 878dddf80df5155e3d94a9e24366310ac32a6f2d3fecb37342ca18b38d5cf43e:
    # the annotated-tag check treats both values as quoted data and validates the signer.
    ('release.yml', 'validate', '8a1d28ddd692ad261b03e0fdb00075b5526914d38c5d9af448b5d9d2e214eaaf'): {'TAG', 'TAGGED_SHA'},
    ('bench.yml', 'bench', '836383ae1fbf4b725d9c7b0375601884902fff4f1a9510872b199caf77a795e9'): {'TIER'},
    ('workers.yml', 'worker', '78051647250c4c30636dfc866d1c0eec6ce72adc9879cac59d60df1acab4dd95'): {'WORKER_EVENT', 'WORKER_MEMORY'},
}


def untrusted(value):
    return isinstance(value, str) and UNTRUSTED.search(value)


def check_shell_defaults(defaults, errors, where):
    if isinstance(defaults, dict) and isinstance(defaults.get('run'), dict):
        if untrusted(defaults['run'].get('shell')):
            errors.append(f'{where}: untrusted expression in shell')


def check_env(env, errors, where):
    if not isinstance(env, dict):
        return set()
    names = {str(name) for name, value in env.items() if untrusted(value)}
    for name in names & SHELL_ENV:
        errors.append(f'{where}: untrusted shell control environment {name}')
    return names


def unquoted_env_reference(run, name):
    # Accept ordinary double-quoted data expansions only. Other shell constructs
    # (including indirect and parameter-operator expansions) fail closed.
    variable = re.escape(name)
    safe = re.compile(r'"[^"\n]*\$(?:' + variable + r'\b|\{' + variable + r'\})[^"\n]*"')
    remainder = safe.sub('', run)
    return re.search(r'\$(?:' + variable + r'\b|\{[^}]*\b' + variable + r'\b[^}]*\}|!)', remainder) is not None


def safe_env_use(run, names, filename, job_id):
    used = {name for name in names if re.search(r'\$(?:' + re.escape(name) + r'\b|\{[^}]*\b' + re.escape(name) + r'\b|!)', run)}
    if not used:
        return True
    key = (filename, job_id, hashlib.sha256(run.encode()).hexdigest())
    if used <= REVIEWED_RUNS.get(key, set()):
        return True
    # Small data-only subset; reject other shell syntax and commands rather than
    # attempting to recognize every interpreter or execution sink.
    if not re.fullmatch(r'(?:echo|git diff) (?:[A-Za-z0-9_./:! -]|"[A-Za-z0-9_./:!-]+"|"\$(?:[A-Za-z_][A-Za-z0-9_]*|\{[A-Za-z_][A-Za-z0-9_]*\})")+', run):
        return False
    return not any(unquoted_env_reference(run, name) for name in used)

class Loader(yaml.SafeLoader):
    pass


def mapping(loader, node, deep=False):
    result = {}
    for key_node, value_node in node.value:
        key = loader.construct_object(key_node, deep=deep)
        if key in result:
            raise ValueError(f'duplicate YAML key: {key}')
        result[key] = loader.construct_object(value_node, deep=deep)
    return result


Loader.add_constructor(yaml.resolver.BaseResolver.DEFAULT_MAPPING_TAG, mapping)


def check_unreviewed(workflow, jobs, errors):
    """Accept only a tiny non-executing data example without a snapshot.

    This is intentionally not shell analysis. In particular, unknown env names,
    outputs, runners, containers, actions and scripts require a full review.
    """
    if set(workflow) - {'name', 'on', True, 'permissions', 'jobs'}:
        errors.append('unreviewed workflow configuration')
    for job_id, job in jobs.items():
        if not isinstance(job, dict):
            continue
        if set(job) - {'name', 'runs-on', 'permissions', 'steps'} or job.get('runs-on') != 'ubuntu-latest':
            errors.append(f'{job_id}: unreviewed job configuration')
        for step in job.get('steps', []):
            if not isinstance(step, dict):
                continue
            if set(step) - {'name', 'uses', 'with', 'run', 'env'}:
                errors.append(f'{job_id}: unreviewed step configuration')
            env = step.get('env', {})
            if not isinstance(env, dict) or set(env) - {'TITLE'}:
                errors.append(f'{job_id}: unreviewed environment')
            elif 'TITLE' in env and (not isinstance(env['TITLE'], str) or
                                     ('${{' in env['TITLE'] and env['TITLE'] != '${{ github.event.pull_request.title }}')):
                errors.append(f'{job_id}: unreviewed TITLE value')
            if 'run' in step and step['run'] not in ('echo safe', 'echo "$TITLE"'):
                errors.append(f'{job_id}: unreviewed script')
            if 'uses' in step:
                ref = step['uses']
                action = ref.split('@')[0].lower() if isinstance(ref, str) else ''
                if action != 'actions/checkout' and ref not in LOCAL_WORKFLOWS:
                    errors.append(f'{job_id}: unreviewed action')
                inputs = step.get('with', {})
                permitted = {'persist-credentials'}
                if not isinstance(inputs, dict) or set(inputs) - permitted:
                    errors.append(f'{job_id}: unreviewed action inputs')
                if env:
                    errors.append(f'{job_id}: unreviewed action environment')


def check_workflow(text, filename, *, package=False):
    errors = []
    try:
        workflow = yaml.load(text, Loader=Loader)
        if not isinstance(workflow, dict):
            raise ValueError('workflow must be a mapping')
        if workflow.get('permissions') != {'contents': 'read'}:
            errors.append('root permissions must be contents: read')
        jobs = workflow.get('jobs')
        if not isinstance(jobs, dict):
            raise ValueError('jobs must be a mapping')
        snapshots = REVIEWED_PACKAGE_WORKFLOWS if package else REVIEWED_WORKFLOWS
        digest = snapshots.get(filename)
        reviewed = isinstance(digest, str) and hashlib.sha256(text.encode()).hexdigest() == digest
        if not reviewed and filename in snapshots and not package:
            errors.append('reviewed workflow changed: full review and digest update required')
        if not reviewed:
            check_unreviewed(workflow, jobs, errors)
        events = workflow.get('on', workflow.get(True))
        check_shell_defaults(workflow.get('defaults'), errors, 'workflow')
        workflow_env = check_env(workflow.get('env'), errors, 'workflow')
        if events == 'pull_request_target' or isinstance(events, (dict, list)) and 'pull_request_target' in events:
            errors.append('pull_request_target is not permitted')
        for job_id, job in jobs.items():
            if not isinstance(job, dict):
                raise ValueError(f'{job_id}: job must be a mapping')
            permissions = job.get('permissions', {'contents': 'read'})
            check_shell_defaults(job.get('defaults'), errors, job_id)
            job_env = workflow_env | check_env(job.get('env'), errors, job_id)
            if not isinstance(permissions, dict):
                errors.append(f'{job_id}: permissions must be a mapping')
            else:
                permission_policy = PACKAGE_WRITE_PERMISSIONS if package else WRITE_PERMISSIONS
                allowed = permission_policy.get((filename, job_id), set()) if reviewed else set()
                for permission, level in permissions.items():
                    if level not in ('read', 'write', 'none') or (level == 'write' and permission not in allowed):
                        errors.append(f'{job_id}: forbidden permission {permission}: {level}')
            nodes = [job] + job.get('steps', [])
            for node in nodes:
                if not isinstance(node, dict):
                    raise ValueError(f'{job_id}: step must be a mapping')
                ref = node.get('uses')
                if ref is not None:
                    if not isinstance(ref, str) or not (ref in LOCAL_WORKFLOWS or
                            node is job and ref in SELF_WORKFLOWS or EXTERNAL.fullmatch(ref)):
                        errors.append(f'{job_id}: forbidden uses: {ref}')
                    if isinstance(ref, str) and ref.lower().startswith('actions/checkout@'):
                        if not isinstance(node.get('with'), dict) or node['with'].get('persist-credentials') is not False:
                            errors.append(f'{job_id}: checkout must disable persisted credentials')
                    inputs = node.get('with', {})
                    if isinstance(inputs, dict):
                        action = ref.split('@')[0].lower() if isinstance(ref, str) else ''
                        for key, value in inputs.items():
                            candidate_checkout = (action == 'actions/checkout' and key == 'ref'
                                                  and value == '${{ github.sha }}')
                            release_artifact = (action == 'actions/download-artifact' and key == 'name'
                                                and value == 'release-artifacts-${{ github.run_attempt }}')
                            consumer_artifact = (filename == 'tests.yml' and job_id == 'consumer-matrix'
                                                 and ref == 'actions/download-artifact@9000827ccba6bdab643e8b6fd33ac0654aef8333'
                                                 and key == 'pattern' and value == 'consumer-*-${{ github.run_attempt }}')
                            if untrusted(value) and (action, key) not in DATA_INPUTS and not candidate_checkout and not release_artifact and not consumer_artifact:
                                errors.append(f'{job_id}: untrusted expression in action input {key}')
                if untrusted(node.get('shell')):
                    errors.append(f'{job_id}: untrusted expression in shell')
                env_names = job_env | check_env(node.get('env'), errors, job_id)
                run = node.get('run', '')
                if not isinstance(run, str) or UNTRUSTED.search(run):
                    errors.append(f'{job_id}: untrusted expression in run')
                elif any(unquoted_env_reference(run, name) for name in env_names):
                    errors.append(f'{job_id}: unquoted untrusted environment in run')
                elif not safe_env_use(run, env_names, filename, job_id):
                    errors.append(f'{job_id}: unreviewed use of untrusted environment')
    except (yaml.YAMLError, ValueError, TypeError) as exc:
        errors.append(f'invalid workflow: {exc}')
    return errors


def check_package_workflows(root):
    errors = []
    present = set(root.glob('packages/*/.github/workflows/*.yml')) | set(root.glob('packages/*/.github/workflows/*.yaml'))
    expected = {root / name for name in REVIEWED_PACKAGE_WORKFLOWS}
    errors.extend((path, 'unknown package workflow requires independent review')
                  for path in sorted(present - expected))
    for name, digest in REVIEWED_PACKAGE_WORKFLOWS.items():
        path = root / name
        try:
            text = path.read_text()
            workflow = yaml.load(text, Loader=Loader)
            if not isinstance(workflow, dict) or not isinstance(workflow.get('jobs'), dict):
                raise ValueError('workflow and jobs must be mappings')
            if digest is None or hashlib.sha256(text.encode()).hexdigest() != digest:
                errors.append((path, 'package workflow requires independent review and digest update'))
            # A trusted snapshot is a review boundary, not a substitute for checking
            # action inputs, shell interpolation, environment and permissions. Apply
            # the same fail-closed structural checks used for root workflows.
            errors.extend((path, error) for error in check_workflow(text, name, package=True))
            if workflow.get('permissions') != {'contents': 'read'}:
                errors.append((path, 'root permissions must be contents: read'))
            for job_id, job in workflow['jobs'].items():
                if not isinstance(job, dict):
                    raise ValueError(f'{job_id}: job must be a mapping')
                permissions = job.get('permissions', {'contents': 'read'})
                reviewed = isinstance(digest, str) and hashlib.sha256(text.encode()).hexdigest() == digest
                allowed = PACKAGE_WRITE_PERMISSIONS.get((name, job_id), set()) if reviewed else set()
                if not isinstance(permissions, dict) or any(
                    level not in ('read', 'none') and not (permission in allowed and level == 'write')
                    for permission, level in permissions.items()
                ):
                    errors.append((path, f'{job_id}: forbidden permissions'))
                steps = job.get('steps', [])
                if not isinstance(steps, list):
                    raise ValueError(f'{job_id}: steps must be a list')
                for node in [job, *steps]:
                    if not isinstance(node, dict):
                        raise ValueError(f'{job_id}: step must be a mapping')
                    ref = node.get('uses')
                    if ref is not None and (not isinstance(ref, str) or not EXTERNAL.fullmatch(ref)):
                        errors.append((path, f'{job_id}: forbidden uses: {ref}'))
                    if isinstance(ref, str) and ref.lower().startswith('actions/checkout@'):
                        if not isinstance(node.get('with'), dict) or node['with'].get('persist-credentials') is not False:
                            errors.append((path, f'{job_id}: checkout must disable persisted credentials'))
        except (OSError, UnicodeError, yaml.YAMLError, ValueError, TypeError) as exc:
            errors.append((path, f'missing or invalid package workflow: {exc}'))
    return errors


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('directory', nargs='?', type=pathlib.Path, default=ROOT / '.github/workflows')
    directory = parser.parse_args().directory
    paths = sorted(directory.glob('*.yml')) + sorted(directory.glob('*.yaml'))
    if not paths:
        print('No workflows found', file=sys.stderr)
        return 1
    errors = [(path, error) for path in paths for error in check_workflow(path.read_text(), path.name)]
    # Missing snapshots can remove a gate just as effectively as modifying one.
    present = {path.name for path in paths}
    errors.extend((directory / name, 'reviewed workflow missing')
                  for name in sorted(REVIEWED_WORKFLOWS.keys() - present))
    errors.extend(check_package_workflows(ROOT))
    for path, error in errors:
        print(f'{path}: {error}', file=sys.stderr)
    if not errors:
        print(f'Checked {len(paths)} workflows')
    return bool(errors)


if __name__ == '__main__':
    sys.exit(main())
