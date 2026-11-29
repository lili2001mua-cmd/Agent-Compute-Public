<?php
// Minimal GitHub REST client for the host. Uses GH_DISPATCH_TOKEN, a fine-grained PAT whose ONLY
// permission is Actions: read+write on the private repo — it cannot read secrets or push code.
// Purpose: let the host start a one-shot workflow when real work is pending, so the repeated
// watching happens free on the host and Actions runs only on demand.
require_once __DIR__ . '/lib.php';

final class GitHub {
    private string $token;
    public string $owner;
    public string $repo;
    public function __construct(?string $token = null, ?string $repo = null) {
        $this->token = $token ?? trainer_secret('GH_DISPATCH_TOKEN');
        if ($this->token === '') throw new RuntimeException('GH_DISPATCH_TOKEN missing in secrets');
        $repo = ($repo !== null && $repo !== '') ? $repo : hv_repo('Agent-Project-Backup', __DIR__ . '/..');
        [$this->owner, $this->repo] = array_pad(explode('/', $repo, 2), 2, '');
    }
    private function req(string $method, string $path, ?array $body = null): array {
        $ch = curl_init("https://api.github.com{$path}");
        $headers = [
            'Authorization: Bearer ' . $this->token,
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
            'User-Agent: trainer-host',
        ];
        $opt = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
                CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers];
        if ($body !== null) { $opt[CURLOPT_POSTFIELDS] = json_encode($body); $headers[] = 'Content-Type: application/json'; $opt[CURLOPT_HTTPHEADER] = $headers; }
        curl_setopt_array($ch, $opt);
        $raw = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($raw === false) throw new RuntimeException("network: $err");
        return ['code' => $code, 'body' => $raw];
    }
    /** Confirm the token can see the repo and reports its Actions scope. */
    public function check(): array {
        $r = $this->req('GET', "/repos/{$this->owner}/{$this->repo}");
        if ($r['code'] !== 200) throw new RuntimeException("repo check HTTP {$r['code']}");
        $j = json_decode($r['body'], true);
        return ['repo' => $j['full_name'] ?? null, 'private' => $j['private'] ?? null];
    }
    /** Re-enable a workflow that was disabled on GitHub's side. Returns true on 204. */
    public function enable(string $workflowFile): bool {
        $r = $this->req('PUT', "/repos/{$this->owner}/{$this->repo}/actions/workflows/{$workflowFile}/enable");
        if ($r['code'] === 204) return true;
        throw new RuntimeException("enable HTTP {$r['code']}: " . substr($r['body'], 0, 200));
    }
    /** Current state of a workflow file: 'active', 'disabled_manually', etc. Needs only Actions:read. */
    public function workflowState(string $workflowFile): string {
        $r = $this->req('GET', "/repos/{$this->owner}/{$this->repo}/actions/workflows/{$workflowFile}");
        if ($r['code'] !== 200) throw new RuntimeException("workflow state HTTP {$r['code']}");
        $j = json_decode($r['body'], true);
        return (string) ($j['state'] ?? '');
    }
    /** Latest run of a workflow file (status/conclusion/url). */
    public function latestRun(string $workflowFile): array {
        $r = $this->req('GET', "/repos/{$this->owner}/{$this->repo}/actions/workflows/{$workflowFile}/runs?per_page=1");
        $j = json_decode($r['body'], true);
        $run = $j['workflow_runs'][0] ?? null;
        return $run ? ['id' => $run['id'], 'status' => $run['status'], 'conclusion' => $run['conclusion'], 'created_at' => $run['created_at']] : [];
    }
    /** Start one run of a workflow file on a ref. Returns true on 204. */
    public function dispatch(string $workflowFile, string $ref, array $inputs = []): bool {
        $r = $this->req('POST', "/repos/{$this->owner}/{$this->repo}/actions/workflows/{$workflowFile}/dispatches",
            array_filter(['ref' => $ref, 'inputs' => $inputs ?: null]));
        if ($r['code'] === 204) return true;
        throw new RuntimeException("dispatch HTTP {$r['code']}: " . substr($r['body'], 0, 200));
    }
}
