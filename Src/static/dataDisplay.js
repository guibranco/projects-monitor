// dataDisplay.js
import { CHART_OPTIONS } from './constants.js';
import { ChartManager } from './charts.js';
import { PendingProcessingTable } from './pendingProcessing.js';
import { ErrorsInboxTable } from './errorsInbox.js';
import { GitHubApiProxyCallersTable } from './gitHubApiProxyCallers.js';
import { getGitHubApiProxyRange } from './gitHubApiProxyRange.js';
import { GitHubApiProxyMap } from './gitHubApiProxyMap.js';

export class DataDisplayManager {
  constructor() {
    this.chartManager = new ChartManager();
    this.pendingProcessing = new PendingProcessingTable(this.chartManager, "pending_processing");
    this.errorsInbox = new ErrorsInboxTable(this.chartManager, "errors_inbox");
    this.gitHubApiProxyCallers = new GitHubApiProxyCallersTable(this.chartManager, "github_api_proxy_callers");
    this.gitHubApiProxyMap = new GitHubApiProxyMap("github_api_proxy_map");
    this.eventAssigned = false;
    this.eventAssignedError = false;
    this.eventAssignedQueues = false;
    this.eventAssignedDbErrors = false;
    this.eventAssignedMsgDetails = false;
    this.eventAssignedWorkers = false;
    this.eventAssignedGStracciniJobs = false;
    this.eventAssignedWorkflowRunsManagement = false;
  }

  #escHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;').replace(/</g, '&lt;')
      .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  /**
   * Draws the AppVeyor data table on the chart manager.
   */
  showAppVeyor(response) {
    this.chartManager.drawDataTable(response.projects, "appveyor", CHART_OPTIONS.table);
  }

  /**
   * Processes and displays various charts and tables based on the provided response data.
   */
  showCPanel(response) {
    this.showErrorFiles(response);

    const gaugeOptions = {
      width: "100%",
      height: "100%",
      min: 0,
      max: 1000,
      greenFrom: 0,
      greenTo: 100,
      yellowFrom: 100,
      yellowTo: 500,
      redFrom: 500,
      redTo: 1000,
    };

    this.chartManager.drawGaugeChart(
      "Log errors",
      response.total_error_messages,
      "gauge_chart_log_errors",
      gaugeOptions
    );

    this.chartManager.drawDataTable(
      response.error_log_messages,
      "error_log_messages",
      CHART_OPTIONS.table
    );
    this.chartManager.drawDataTable(response.cronjobs, "cronjobs", CHART_OPTIONS.table);
    this.chartManager.drawGaugeChart("Emails", response.emails, "gauge_chart_emails", gaugeOptions);

    // Process usage data
    const ids = {
      lvecpu: "gauge_chart_cpu",
      lvememphy: "gauge_chart_memory",
      lvenproc: "gauge_chart_process",
    };

    const labels = {
      lvecpu: "CPU",
      lvememphy: "Memory",
      lvenproc: "Processes",
    };

    const usageData = response.usage.map((item) => ({
      elementId: ids[item.id],
      label: labels[item.id],
      value: parseFloat(item.usage),
      maximum: item.maximum || 100,
    }));

    for (const item of usageData) {
      const greenTo = parseInt(item.maximum * 0.5);
      const yellowTo = parseInt(item.maximum * 0.75);

      const gaugeOptionsUsage = {
        width: "100%",
        height: "100%",
        min: 0,
        max: item.maximum,
        greenFrom: 0,
        greenTo,
        yellowFrom: greenTo,
        yellowTo,
        redFrom: yellowTo,
        redTo: item.maximum,
      };
      this.chartManager.drawGaugeChart(item.label, item.value, item.elementId, gaugeOptionsUsage);
    }
  }

  /**
   * Renders error log files in a data table with delete actions.
   *
   * The function checks if there is more than one error log file in the response.
   * If so, it prepares the data to include delete buttons for each file and renders
   * it using the chartManager. It also sets up an event listener to handle delete
   * button clicks, confirming deletion with the user before proceeding.
   */
  showErrorFiles(response) {
    if (response.error_log_files.length <= 1) {
      this.chartManager.drawDataTable([[]], "error_log_files", CHART_OPTIONS.table);
      return;
    }

    if (response.error_log_files.length > 1) {
      const errorFilesTableData = response.error_log_files;
      errorFilesTableData[0].unshift("Actions");
      for (let i = 1; i < errorFilesTableData.length; i++) {
        const directory = errorFilesTableData[i][0];
        errorFilesTableData[i].unshift(
          `<button 
             class="btn btn-danger btn-sm" 
             data-action="delete" 
             data-directory="${directory}"
             aria-label="Delete error_log file from ${directory} directory">Delete</button>`
        );
      }

      this.chartManager.drawDataTable(
        errorFilesTableData,
        "error_log_files",
        CHART_OPTIONS.table
      );

      if (this.eventAssignedError === false) {
        this.eventAssignedError = true;
        document
          .getElementById("error_log_files")
          ?.addEventListener("click", (e) => {
            const deleteButton = e.target.closest('[data-action="delete"]');
            if (deleteButton) {
              const { directory } = deleteButton.dataset;
              window.confirmDeleteError?.(directory, () => window.deleteErrorLogFile?.(directory));
            }
          });
      }
    }
  }

  /**
   * Draws a data table for domains using the chart manager.
   */
  showDomains(response) {
    this.chartManager.drawDataTable(response.domains, "domains", CHART_OPTIONS.table);
  }

  /**
   * Updates the GitHub dashboard with latest release information and API usage metrics.
   *
   * This function processes a response object containing GitHub data, updating the DOM with the latest release details,
   * and rendering gauge charts for API usage, issues, and pull requests. It also populates various data tables with
   * specific data from the response.
   *
   * @param {Object} response - The response object containing GitHub data, including latest releases, issues, pull requests,
   *                             and API usage statistics.
   */
  showGitHub(response) {
    const releaseElement = document.getElementById("latest_release");
    if (response.latest_release !== undefined && releaseElement) {
      const r = response.latest_release;
      releaseElement.innerHTML = `
        <div class="release-notes">
          <div class="release-notes-header">
            <div class="release-notes-heading">
              <span class="release-notes-eyebrow">Latest Release</span>
              <a class="release-notes-title" href="${r.release_url}" target="_blank" rel="noopener noreferrer">${this.#escHtml(r.title)}</a>
            </div>
            <div class="release-notes-badges">
              <a href="https://github.com/${r.repository}" target="_blank" rel="noopener noreferrer">
                <img alt="repository" src="https://img.shields.io/badge/${r.repository}-black?style=flat&amp;logo=github">
              </a>
              <a href="https://github.com/${r.author}" target="_blank" rel="noopener noreferrer">
                <img alt="author" src="https://img.shields.io/badge/${r.author}-black?style=social&amp;logo=github">
              </a>
            </div>
          </div>
          <div class="release-notes-meta"><i class="bi bi-clock-history me-1"></i>${this.#escHtml(r.published)}</div>
          <div class="release-notes-body">${r.description}</div>
        </div>`;
    }

    const gaugeOptions = {
      width: "100%",
      height: "100%",
      min: 0,
      max: 1000,
      greenFrom: 0,
      greenTo: 250,
      yellowFrom: 250,
      yellowTo: 500,
      redFrom: 500,
      redTo: 1000,
    };

    const apiUsageCore = { used: 0, limit: 5000 };

    if (
      response.api_usage_core?.limit !== undefined &&
      response.api_usage_core?.used !== undefined
    ) {
      apiUsageCore.used = response.api_usage_core.used;
      apiUsageCore.limit = response.api_usage_core.limit;
    }

    const apiUsageGaugeOptions = {
      width: "100%",
      height: "100%",
      min: 0,
      max: apiUsageCore.limit,
      greenFrom: 0,
      greenTo: apiUsageCore.limit * 0.6,
      yellowFrom: apiUsageCore.limit * 0.6,
      yellowTo: apiUsageCore.limit * 0.8,
      redFrom: apiUsageCore.limit * 0.8,
      redTo: apiUsageCore.limit,
    };

    this.chartManager.drawGaugeChart(
      "GH API Usage",
      apiUsageCore.used,
      "gauge_chart_github_usage",
      apiUsageGaugeOptions
    );

    this.chartManager.drawGaugeChart(
      "GH Issues",
      response.issues.total_count,
      "gauge_chart_issues",
      gaugeOptions
    );
    this.chartManager.drawGaugeChart(
      "GH PRs",
      response.pull_requests.total_count,
      "gauge_chart_pull_requests",
      gaugeOptions
    );

    // Draw all the data tables
    this.chartManager.drawDataTable(
      response.pull_requests.awaiting_triage,
      "pull_requests_triage",
      CHART_OPTIONS.table
    );
    this.chartManager.drawDataTable(
      response.pull_requests.latest,
      "pull_requests_latest",
      CHART_OPTIONS.table
    );
    this.chartManager.drawDataTable(
      response.pull_requests.authored,
      "pull_requests_authored",
      CHART_OPTIONS.table
    );
    this.chartManager.drawDataTable(
      response.pull_requests.blocked,
      "pull_requests_blocked",
      CHART_OPTIONS.table
    );
    this.chartManager.drawDataTable(response.issues.assigned, "assigned", CHART_OPTIONS.table);
    this.chartManager.drawDataTable(response.issues.authored, "issues_authored", CHART_OPTIONS.table);
    this.chartManager.drawDataTable(response.issues.bug, "bug", CHART_OPTIONS.table);
    this.chartManager.drawDataTable(response.issues.blocked, "issues_blocked", CHART_OPTIONS.table);
    this.chartManager.drawDataTable(response.issues.triage, "triage", CHART_OPTIONS.table);
    this.chartManager.drawDataTable(response.issues.wip, "wip", CHART_OPTIONS.table);
    this.chartManager.drawDataTable(response.issues.others, "issues", CHART_OPTIONS.table);
    this.chartManager.drawDataTable(response.accounts_usage, "accounts_usage", CHART_OPTIONS.table);
    this.chartManager.drawDataTable(response.api_usage, "api_usage", CHART_OPTIONS.table);
  }

  /**
   * Draws health check data on a chart using the provided response.
   */
  showHealthChecksIo(response) {
    this.chartManager.drawDataTable(response["checks"], "healthchecksio", CHART_OPTIONS.table);
  }

  /**
   * Renders various charts and tables based on the provided response data.
   *
   * This function processes the response to draw a gauge chart, pie chart, and data table.
   * It also conditionally adds delete buttons to the applications data table and assigns an event listener
   * for handling delete actions. The function ensures that only one set of charts and tables are rendered
   * based on the length of the `response.byApplications` array.
   *
   * @param {Object} response - An object containing grouped messages, total count, and by-applications data.
   */
  showMessages(response) {
    const gaugeOptions = {
      width: "100%",
      height: "100%",
      min: 0,
      max: 3000,
      greenFrom: 0,
      greenTo: 500,
      yellowFrom: 500,
      yellowTo: 1000,
      redFrom: 1000,
      redTo: 3000,
    };

    const optionsByApplications = {
      title: "Messages by applications",
      legend: { position: "right" },
    };

    // Build grouped table: inject an Actions column using the sample_id (index 5)
    // and raw text values (indices 6-7) that PHP appends after the five display values.
    const rawGrouped = response.grouped;
    const truncateGroupedBtn = document.getElementById("btn_truncate_messages_grouped");
    let groupedDisplay = [];
    if (rawGrouped.length > 1) {
      if (truncateGroupedBtn) truncateGroupedBtn.style.display = "";
      groupedDisplay.push(["Actions", ...rawGrouped[0]]);
      for (let i = 1; i < rawGrouped.length; i++) {
        const row = rawGrouped[i];
        const sampleId = row[5] ?? 0;
        const rawApp   = row[6] ?? row[0];
        const rawMsg   = row[7] ?? row[1];
        const btn = `<button class="btn btn-sm btn-view-details py-0 px-2"
          data-action="view-msg-details"
          data-sample-id="${sampleId}"
          data-app="${this.#escHtml(rawApp)}"
          data-msg="${this.#escHtml(rawMsg)}"
          aria-label="View individual messages"
          title="View individual messages">
          <i class="bi bi-eye-fill"></i>
        </button>`;
        groupedDisplay.push([btn, row[0], row[1], row[2], row[3], row[4]]);
      }
    } else {
      if (truncateGroupedBtn) truncateGroupedBtn.style.display = "none";
      groupedDisplay = rawGrouped;
    }
    this.chartManager.drawDataTable(groupedDisplay, "messages_grouped", CHART_OPTIONS.table);

    if (!this.eventAssignedMsgDetails) {
      this.eventAssignedMsgDetails = true;
      document.getElementById("messages_grouped")?.addEventListener("click", (e) => {
        const btn = e.target.closest('[data-action="view-msg-details"]');
        if (btn) {
          window.openMessageDetails?.(
            btn.dataset.sampleId,
            btn.dataset.app,
            btn.dataset.msg
          );
        }
      });
    }

    this.chartManager.drawGaugeChart(
      "PM messages",
      response.total,
      "gauge_chart_pm_messages",
      gaugeOptions
    );
    this.chartManager.drawPieChart(response.byApplications, "pie_chart_2", optionsByApplications);

    const truncateBtn = document.getElementById("btn_truncate_messages");

    if (response.byApplications.length === 1) {
      if (truncateBtn) truncateBtn.style.display = "none";
      this.chartManager.drawDataTable([[]], "messages_by_applications", CHART_OPTIONS.table);
      return;
    }

    if (response.byApplications.length > 1) {
      if (truncateBtn) truncateBtn.style.display = "";
      const byApplicationsTableData = response.byApplications;
      byApplicationsTableData[0].unshift("Actions");
      for (let i = 1; i < byApplicationsTableData.length; i++) {
        const safeAppName = encodeURIComponent(byApplicationsTableData[i][0]);
        byApplicationsTableData[i].unshift(
          `<button 
             class="btn btn-danger btn-sm" 
             data-action="delete" 
             data-application="${safeAppName}"
             aria-label="Delete messages for ${safeAppName}">Delete</button>`
        );
      }

      this.chartManager.drawDataTable(
        byApplicationsTableData,
        "messages_by_applications",
        CHART_OPTIONS.table
      );

      if (this.eventAssigned === false) {
        this.eventAssigned = true;
        document
          .getElementById("messages_by_applications")
          ?.addEventListener("click", (e) => {
            const deleteButton = e.target.closest('[data-action="delete"]');
            if (deleteButton) {
              const { application } = deleteButton.dataset;
              window.confirmDelete?.(application, () => window.deleteMessageByApplication?.(application));
            }
          });
      }
    }
  }

  /**
   * Renders the Errors page's single list (errors-inbox): the grouped errors
   * of every source with source chips, the error_log files list, the
   * "Log errors" tile (entries not ingested yet) and the truncate buttons.
   */
  showErrorsInbox(response) {
    this.errorsInbox.update(response);
    this.showErrorFiles({ error_log_files: response.errorLogFiles || [] });

    const pending = response.sources?.error_log?.occurrences ?? 0;
    this.chartManager.drawGaugeChart("Log errors", pending, "gauge_chart_log_errors", {
      min: 0,
      max: 1000,
      yellowFrom: 100,
      redFrom: 500,
    });

    const truncateMessages = document.getElementById("btn_truncate_messages_grouped");
    if (truncateMessages) {
      truncateMessages.style.display = (response.sources?.app?.groups ?? 0) > 0 ? "" : "none";
    }

    const truncateDbErrors = document.getElementById("btn_truncate_db_errors");
    if (truncateDbErrors) {
      truncateDbErrors.style.display = (response.sources?.php?.groups ?? 0) > 0 ? "" : "none";
    }
  }

  /**
   * Renders the DB-backed errors table with per-path delete and a truncate-all button.
   */
  showDbErrors(response) {
    const counterEl  = document.getElementById("counter_db_error_messages");
    const truncateBtn = document.getElementById("btn_truncate_db_errors");
    const container  = document.getElementById("db_error_messages");
    if (!container) return;

    const total = response.total ?? 0;

    if (!response.errors || response.errors.length === 0) {
      if (truncateBtn) truncateBtn.style.display = "none";
      this.chartManager.drawDataTable([[]], "db_error_messages", CHART_OPTIONS.table);
      if (counterEl) counterEl.textContent = total;
      return;
    }

    if (truncateBtn) truncateBtn.style.display = "";

    const header = ["Date", "Log File", "Error", "Location", "Actions"];
    const rows = response.errors.map(err => {
      const basePath       = (err.error_log_path ?? '').split('/').pop();
      const truncatedError = (err.error ?? '').length > 120
        ? err.error.substring(0, 120) + '…'
        : (err.error ?? '');
      const safePath = encodeURIComponent(err.error_log_path ?? '');
      const btn = `<button class="btn btn-danger btn-sm"
                  data-action="delete-path"
                  data-path="${safePath}"
                  title="Delete all errors for this log file"
                  aria-label="Delete all errors for ${this.#escHtml(basePath)}">
            <i class="bi bi-trash2"></i>
          </button>`;
      const logFile = `<span title="${this.#escHtml(err.error_log_path)}">${this.#escHtml(basePath)}</span>`;
      const errorCell = `<span title="${this.#escHtml(err.error)}">${this.#escHtml(truncatedError)}</span>`;
      return [this.#escHtml(err.date), logFile, errorCell, this.#escHtml(`${err.file}:${err.line}`), btn];
    });

    this.chartManager.drawDataTable([header, ...rows], "db_error_messages", CHART_OPTIONS.table);
    if (counterEl) counterEl.textContent = total;

    if (!this.eventAssignedDbErrors) {
      this.eventAssignedDbErrors = true;
      container.addEventListener("click", (e) => {
        const btn = e.target.closest('[data-action="delete-path"]');
        if (!btn) return;
        const decoded = decodeURIComponent(btn.dataset.path ?? '');
        window.confirmDeleteErrorsByPath?.(decoded, () => window.deleteErrorsByPath?.(decoded));
      });
    }
  }

  /**
   * Updates the inner HTML of an element with id "postman" if the response has a defined usage property.
   */
  showPostman(response) {
    if (typeof response.usage === "undefined") {
      return;
    }
    const postman = document.getElementById("postman");
    if (postman) postman.innerHTML = response.usage;
  }

  /**
   * Draws a data table and a gauge chart based on the response queues data.
   */
  showQueues(response) {
    const gaugeOptions = {
      width: "100%",
      height: "100%",
      min: 0,
      max: 10000,
      greenFrom: 0,
      greenTo: 500,
      yellowFrom: 500,
      yellowTo: 1000,
      redFrom: 1000,
      redTo: 10000,
    };

    this.chartManager.drawDataTable(response.queues, "queues", CHART_OPTIONS.table);
    this.chartManager.drawGaugeChart("Queues", response.total, "gauge_chart_queues", gaugeOptions);

    if (this.eventAssignedQueues === false) {
      this.eventAssignedQueues = true;
      document
        .getElementById("queues")
        ?.addEventListener("click", (e) => {
          const purgeButton = e.target.closest('[data-action="purge"]');
          if (purgeButton) {
            const { host, vhost, queue } = purgeButton.dataset;
            const decodedQueue = decodeURIComponent(queue);
            window.confirmPurgeQueue?.(decodedQueue, () => window.purgeQueue?.(host, vhost, queue));
          }
        });
    }
  }

  /**
   * Draws the WebhooksHandler broker usage table (one row per broker
   * connection) and a gauge with the highest "% of monthly limit" across
   * them — the broker nearest to being blocked by CloudAMQP. Usage is the
   * CloudAMQP-counted figure (published payloads × message cost), so it is
   * directly comparable with the CloudAMQP console.
   */
  showBrokerUsage(response) {
    const gaugeOptions = {
      width: "100%",
      height: "100%",
      min: 0,
      max: 100,
      greenFrom: 0,
      greenTo: 70,
      yellowFrom: 70,
      yellowTo: 90,
      redFrom: 90,
      redTo: 100,
    };

    const caption = document.getElementById("broker_usage_caption");
    if (caption) {
      const period = response.period ? `Period ${response.period}` : "Broker usage";
      const totals = response.limit
        ? ` · ${Number(response.usage).toLocaleString()} / ${Number(response.limit).toLocaleString()} across all brokers (${response.percent}%)`
        : "";
      caption.textContent = `${period} · ×${response.messageCost} per payload (publish + deliveries)${totals}`;
    }

    this.chartManager.drawDataTable(response.brokers, "broker_usage", CHART_OPTIONS.table);
    this.chartManager.drawGaugeChart(
      "Broker Quota %",
      Number(response.maxPercent ?? 0),
      "gauge_chart_broker_usage",
      gaugeOptions
    );
  }

  /**
   * Draws the WebhooksHandler throttled repositories table (one row per
   * installation and repository whose payloads went to the Throttled Queue,
   * most recently throttled first) with the throttle settings as a caption.
   * The handler counts in memory, so the table resets when it restarts.
   */
  showThrottledRepositories(response) {
    const caption = document.getElementById("throttled_repositories_caption");
    if (caption && response.loading) {
      caption.textContent = "Loading throttle status…";
    } else if (caption) {
      const settings = response.enabled
        ? `Throttle on · ${response.permitsPerMinute}/min per repository, burst ${response.burstSize}, drain ${response.drainPerMinute}/min`
        : "Throttle off";
      const noun = response.total === 1 ? "repository" : "repositories";
      const totals = response.total
        ? ` · ${Number(response.throttled).toLocaleString()} payloads throttled across ${response.total} ${noun}`
        : " · no repository throttled since the handler started";
      caption.textContent = `${settings}${totals}`;
    }

    this.chartManager.drawDataTable(response.repositories, "throttled_repositories", CHART_OPTIONS.table);
  }

  /**
   * Caption of the github-api-proxy section: version and health, then the
   * chosen range's totals; zero-valued problem counts are left out.
   */
  gitHubApiProxyCaption(response) {
    if (response.loading || !response.summary || !response.health) {
      return "Loading GitHub API proxy stats…";
    }

    const health = response.health;
    const summary = response.summary;
    const format = (value) => Number(value).toLocaleString();
    const countIf = (value, text) => (value > 0 ? `${format(value)} ${text}` : null);

    const service = [
      health.version ? `v${health.version}` : "version unknown",
      health.status === "ok" ? "healthy" : health.status,
      health.database === "ok" ? null : `database ${health.database}`,
      countIf(health.dropped, "log rows dropped"),
    ];
    const totals = [
      `${format(summary.requests)} requests`,
      `${format(summary.callers)} ${summary.callers === 1 ? "caller" : "callers"}`,
      `${format(summary.errors)} errors`,
      countIf(summary.rateLimited, "rate limited"),
      countIf(summary.upstreamFailures, "GitHub unreachable"),
      countIf(summary.blocked, "blocked by the allow-list"),
      `avg ${Number(summary.avgDurationMs).toLocaleString(undefined, { maximumFractionDigits: 1 })} ms`,
    ];

    const period = response.range?.label ?? "last 24 hours";
    return `${service.filter(Boolean).join(", ")} · ${period}: ${totals.filter(Boolean).join(" · ")}`;
  }

  /**
   * Draws the github-api-proxy section: a caption with the service health and
   * the chosen range's totals, the requests/errors chart, the flow map, the
   * callers table and each caller's current GitHub rate limits.
   */
  showGitHubApiProxy(response) {
    // A slow answer for a range that is no longer selected is dropped.
    if (response.range && response.range.key !== getGitHubApiProxyRange()) {
      return;
    }

    // The flow map comes straight from the proxy, so it loads even when the stats call failed.
    // load() handles its own failures, so nothing is left to await.
    void this.gitHubApiProxyMap.load(getGitHubApiProxyRange());

    const caption = document.getElementById("github_api_proxy_caption");
    if (caption) {
      caption.textContent = response.error
        ? `${response.error} - showing the last stats loaded, retrying every minute.`
        : this.gitHubApiProxyCaption(response);
      caption.classList.toggle(
        "text-warning",
        Boolean(response.error) || (Boolean(response.health) && response.health.status !== "ok")
      );
    }

    if (response.error) {
      return;
    }

    const counter = document.getElementById("counter_github_api_proxy");
    if (counter && response.summary) {
      counter.textContent = Number(response.summary.requests).toLocaleString();
    }

    this.chartManager.drawLineChart(response.timeline, "github_api_proxy_timeline", {
      legend: { position: "right" },
      pointSize: 5,
      series: {
        0: { color: "#7FFF00" },
        1: { color: "#ff5c5c" },
      },
      hAxis: { title: response.timeline?.[0]?.[0] ?? "Hour", textStyle: { fontSize: 10 } },
    });
    this.gitHubApiProxyCallers.update(response.callers, response.callerTypes);
    this.chartManager.drawDataTable(response.rateLimits, "github_api_proxy_rate_limits", CHART_OPTIONS.table);
    this.chartManager.drawDataTable(response.routes ?? [], "github_api_proxy_routes", CHART_OPTIONS.table);
    this.chartManager.drawDataTable(response.requests ?? [], "github_api_proxy_requests", CHART_OPTIONS.table);
  }

  /**
   * Draws a data table using the provided response.
   */
  showUpTimeRobot(response) {
    this.chartManager.drawDataTable(response.monitors, "uptimerobot", CHART_OPTIONS.table);
  }

  /**
   * Draws a data table listing Vercel projects with their deployment status.
   */
  showVercel(response) {
    this.chartManager.drawDataTable(response.projects, "vercel", CHART_OPTIONS.table);
  }

  /**
   * Draws a data table listing Cloudflare domains (zones) with their status and plan.
   */
  showCloudflare(response) {
    this.chartManager.drawDataTable(response.zones, "cloudflare", CHART_OPTIONS.table);
  }

  /**
   * Draws a data table listing Cloudflare Pages projects with their latest production deployment status.
   */
  showCloudflarePages(response) {
    this.chartManager.drawDataTable(response.projects, "cloudflare_pages", CHART_OPTIONS.table);
  }

  /**
   * Draws a data table listing Cloudflare Workers with their latest build status.
   */
  showCloudflareWorkers(response) {
    this.chartManager.drawDataTable(response.workers, "cloudflare_workers", CHART_OPTIONS.table);
  }

  /**
   * Draws a data table listing Render services with their latest deploy status.
   */
  showRender(response) {
    this.chartManager.drawDataTable(response.services, "render", CHART_OPTIONS.table);
  }

  /**
   * Updates charts and displays webhook statistics based on response data.
   */
  showWebhook(response) {
    const optionsStatistics = {
      title: "Webhooks by date",
      legend: { position: "right" },
      pointSize: 7,
      hAxis: {
        title: "Date",
        textStyle: {
          fontSize: 10,
        },
      },
    };

    const optionsStatisticsGitHub = {
      title: "GitHub webhooks by date",
      legend: "none",
      series: {
        0: { color: "green" },
      },
      pointSize: 7,
      hAxis: {
        title: "Date",
        textStyle: {
          fontSize: 10,
        },
      },
    };

    const optionsEvents = {
      title: "GitHub events by type",
      legend: { position: "right" },
    };

    const gaugeOptionsTotal = {
      width: "100%",
      height: "100%",
      min: 0,
      max: 1000000,
      greenFrom: 0,
      greenTo: 350000,
      yellowFrom: 350000,
      yellowTo: 700000,
      redFrom: 700000,
      redTo: 1000000,
    };

    const gaugeOptions = {
      width: "100%",
      height: "100%",
      min: 0,
      max: 1000,
      greenFrom: 0,
      greenTo: 50,
      yellowFrom: 50,
      yellowTo: 100,
      redFrom: 100,
      redTo: 1000,
    };

    const hooksLastCheck = document.getElementById("hooks_last_check");
    if (response.check_hooks_date !== undefined && hooksLastCheck) {
      const checkHooksDate = new Date(response.check_hooks_date);
      hooksLastCheck.innerHTML = `<b>Date: </b> ${checkHooksDate.toString()}`;
    }

    this.chartManager.drawLineChart(response.statistics, "webhooks_statistics", optionsStatistics);
    this.chartManager.drawLineChart(
      response.statistics_github,
      "webhooks_statistics_github",
      optionsStatisticsGitHub
    );
    this.chartManager.drawDataTable(response.senders, "senders", CHART_OPTIONS.table);
    this.chartManager.drawDataTable(response.repositories, "repositories", CHART_OPTIONS.table);
    this.chartManager.drawDataTable(
      response.installation_repositories,
      "installed_repositories",
      CHART_OPTIONS.table
    );
    this.chartManager.drawDataTable(response.branches, "branches", CHART_OPTIONS.table);
    this.chartManager.drawDataTable(response.pull_requests, "pull_requests", CHART_OPTIONS.table);
    this.chartManager.drawDataTable(response.feed, "feed", CHART_OPTIONS.table, 6);
    this.chartManager.drawPieChart(response.events, "pie_chart_1", optionsEvents);
    this.chartManager.drawGaugeChart(
      "GH WH",
      response.total,
      "gauge_chart_webhooks",
      gaugeOptionsTotal
    );
    this.chartManager.drawGaugeChart(
      "GH WRs",
      response.total_workflow_runs,
      "gauge_chart_workflows_runs",
      gaugeOptions
    );
    this.chartManager.drawGaugeChart(
      "Bot Installs",
      response.installations,
      "gauge_chart_bot_installations",
      gaugeOptions
    );
    this.chartManager.drawGaugeChart(
      "Bot Repos",
      response.installation_repositories_count,
      "gauge_chart_bot_repositories",
      gaugeOptions
    );
  }

  /**
   * Renders pull requests pending processing from the webhooks /pull-requests/processing endpoint.
   */
  #stateBadgeClass(state) {
    switch (state) {
      case "NEW":          return "bg-primary";
      case "RE_REQUESTED": return "bg-warning text-dark";
      case "UPDATED":      return "bg-info text-dark";
      case "PROCESSING":   return "bg-danger";
      case "IDLE":         return "bg-dark";
      default:             return "bg-secondary";
    }
  }

  /**
   * Maps a count to a severity badge class: 0 green, few yellow, mid orange, lots red.
   */
  #countBadgeClass(count) {
    if (count <= 0) return "badge-count-none";
    if (count <= 10) return "badge-count-few";
    if (count <= 100) return "badge-count-mid";
    return "badge-count-lots";
  }

  #countBadge(count, cls = this.#countBadgeClass(count)) {
    return `<span class="badge badge-count ${cls}">${Number(count).toLocaleString()}</span>`;
  }

  #stateBadge(state) {
    return `<span class="badge ${this.#stateBadgeClass(state)}">${this.#escHtml(state)}</span>`;
  }

  #fmt(value) {
    return value ? this.#escHtml(value) : '—';
  }

  #repoLink(owner, name) {
    return `<a href="https://github.com/${this.#escHtml(owner)}/${this.#escHtml(name)}" target="_blank" rel="noopener noreferrer">${this.#escHtml(owner)}/${this.#escHtml(name)}</a>`;
  }

  #refCell(ref) {
    const short = ref ? this.#escHtml(ref.replace('refs/heads/', '')) : '—';
    return `<span title="${this.#escHtml(ref ?? '')}">${short}</span>`;
  }

  /**
   * Renders a flat array of items as a table with a counter badge and a
   * friendly empty state (the Idle Pull Requests section).
   */
  #renderList(response, elementId, emptyMessage, columns) {
    const container = document.getElementById(elementId);
    const counterEl = document.getElementById(`counter_${elementId}`);
    if (!container) return;

    const items = Array.isArray(response) ? response : [];

    if (items.length === 0) {
      if (counterEl) counterEl.textContent = 0;
      container.innerHTML = `<p class="text-muted text-center py-3 mb-0">${emptyMessage}</p>`;
      return;
    }

    const header = columns.map((c) => c.label);
    const rows = items.map((item) => columns.map((c) => c.render(item)));

    this.chartManager.drawDataTable([header, ...rows], elementId, CHART_OPTIONS.table);
    if (counterEl) counterEl.textContent = items.length;
  }

  /**
   * Renders one of the eight "<Entity> pending processing" endpoints into
   * the merged Pending processing table (#pending_processing), which shows
   * every entity in one table with filter chips.
   */
  #renderProcessingList(response, elementId, columns) {
    this.pendingProcessing.update(elementId, response, columns);
  }

  /**
   * Renders branch create/delete events pending processing.
   */
  showBranchesProcessing(response) {
    this.#renderProcessingList(response, "branches_processing", [
      { label: "#Seq", render: (i) => i.sequence },
      { label: "Repository", render: (i) => this.#repoLink(i.repositoryOwner, i.repositoryName) },
      { label: "Ref", render: (i) => this.#refCell(i.ref) },
      { label: "Ref Type", render: (i) => this.#fmt(i.refType) },
      { label: "Event", render: (i) => this.#fmt(i.event) },
      { label: "Sender", render: (i) => this.#fmt(i.senderLogin) },
      { label: "State", render: (i) => this.#stateBadge(i.processingState) },
      { label: "Processing Date", render: (i) => this.#fmt(i.processingDate) },
      { label: "Receiver", render: (i) => this.#fmt(i.webhooksReceiverVersion) },
      { label: "Handler", render: (i) => this.#fmt(i.webhooksHandlerVersion) },
      { label: "Bot", render: (i) => this.#fmt(i.gstracciniBotVersion) },
    ]);
  }

  /**
   * Renders pull request comment events pending processing.
   */
  showCommentsProcessing(response) {
    this.#renderProcessingList(response, "comments_processing", [
      { label: "#Seq", render: (i) => i.sequence },
      { label: "Repository", render: (i) => this.#repoLink(i.repositoryOwner, i.repositoryName) },
      { label: "PR", render: (i) => `<a href="https://github.com/${this.#escHtml(i.repositoryOwner)}/${this.#escHtml(i.repositoryName)}/pull/${i.pullRequestNumber}" target="_blank" rel="noopener noreferrer">#${i.pullRequestNumber}</a>` },
      { label: "Comment ID", render: (i) => this.#fmt(i.commentId) },
      { label: "Comment Sender", render: (i) => this.#fmt(i.commentSender) },
      { label: "Sender", render: (i) => this.#fmt(i.senderLogin) },
      { label: "State", render: (i) => this.#stateBadge(i.processingState) },
      { label: "Processing Date", render: (i) => this.#fmt(i.processingDate) },
      { label: "Receiver", render: (i) => this.#fmt(i.webhooksReceiverVersion) },
      { label: "Handler", render: (i) => this.#fmt(i.webhooksHandlerVersion) },
      { label: "Bot", render: (i) => this.#fmt(i.gstracciniBotVersion) },
    ]);
  }

  /**
   * Renders GitHub App installation events pending processing.
   */
  showInstallationsProcessing(response) {
    this.#renderProcessingList(response, "installations_processing", [
      { label: "#Seq", render: (i) => i.sequence },
      { label: "Account", render: (i) => this.#fmt(i.accountLogin) },
      { label: "Account Type", render: (i) => this.#fmt(i.accountType) },
      { label: "Repo Selection", render: (i) => this.#fmt(i.repositorySelection) },
      { label: "Sender", render: (i) => this.#fmt(i.senderLogin) },
      { label: "Status", render: (i) => this.#fmt(i.status) },
      { label: "State", render: (i) => this.#stateBadge(i.processingState) },
      { label: "Processing Date", render: (i) => this.#fmt(i.processingDate) },
      { label: "Receiver", render: (i) => this.#fmt(i.webhooksReceiverVersion) },
      { label: "Handler", render: (i) => this.#fmt(i.webhooksHandlerVersion) },
      { label: "Bot", render: (i) => this.#fmt(i.gstracciniBotVersion) },
    ]);
  }

  /**
   * Renders issue events pending processing.
   */
  showIssuesProcessing(response) {
    this.#renderProcessingList(response, "issues_processing", [
      { label: "#Seq", render: (i) => i.sequence },
      { label: "Repository", render: (i) => this.#repoLink(i.repositoryOwner, i.repositoryName) },
      { label: "Issue", render: (i) => `<a href="https://github.com/${this.#escHtml(i.repositoryOwner)}/${this.#escHtml(i.repositoryName)}/issues/${i.number}" target="_blank" rel="noopener noreferrer">#${i.number}</a>` },
      { label: "Sender", render: (i) => this.#fmt(i.senderLogin) },
      { label: "State", render: (i) => this.#stateBadge(i.processingState) },
      { label: "Processing Date", render: (i) => this.#fmt(i.processingDate) },
      { label: "Receiver", render: (i) => this.#fmt(i.webhooksReceiverVersion) },
      { label: "Handler", render: (i) => this.#fmt(i.webhooksHandlerVersion) },
      { label: "Bot", render: (i) => this.#fmt(i.gstracciniBotVersion) },
    ]);
  }

  /**
   * Renders push events pending processing.
   */
  showPushesProcessing(response) {
    this.#renderProcessingList(response, "pushes_processing", [
      { label: "#Seq", render: (i) => i.sequence },
      { label: "Repository", render: (i) => this.#repoLink(i.repositoryOwner, i.repositoryName) },
      { label: "Ref", render: (i) => this.#refCell(i.ref) },
      { label: "Sender", render: (i) => this.#fmt(i.senderLogin) },
      { label: "State", render: (i) => this.#stateBadge(i.processingState) },
      { label: "Processing Date", render: (i) => this.#fmt(i.processingDate) },
      { label: "Receiver", render: (i) => this.#fmt(i.webhooksReceiverVersion) },
      { label: "Handler", render: (i) => this.#fmt(i.webhooksHandlerVersion) },
      { label: "Bot", render: (i) => this.#fmt(i.gstracciniBotVersion) },
    ]);
  }

  /**
   * Renders pull request events pending processing.
   */
  showWebhookPullRequestsProcessing(response) {
    this.#renderProcessingList(response, "pr_processing", [
      { label: "#Seq", render: (i) => i.sequence },
      { label: "Repository", render: (i) => this.#repoLink(i.repositoryOwner, i.repositoryName) },
      { label: "PR", render: (i) => `<a href="https://github.com/${this.#escHtml(i.repositoryOwner)}/${this.#escHtml(i.repositoryName)}/pull/${i.number}" target="_blank" rel="noopener noreferrer">#${i.number}</a>` },
      { label: "Sender", render: (i) => this.#fmt(i.senderLogin ?? i.sender) },
      { label: "Branch", render: (i) => this.#refCell(i.ref) },
      { label: "State", render: (i) => this.#stateBadge(i.processingState) },
      { label: "Processing Date", render: (i) => this.#fmt(i.processingDate) },
      { label: "Receiver", render: (i) => this.#fmt(i.webhooksReceiverVersion) },
      { label: "Handler", render: (i) => this.#fmt(i.webhooksHandlerVersion) },
      { label: "Bot", render: (i) => this.#fmt(i.gstracciniBotVersion) },
    ]);
  }

  /**
   * Badge for an Idle Pull Request's backoff status (webhooks ADR-0010):
   * DUE is in line for an Idle Retry, WAITING is inside its backoff window,
   * GAVE_UP hit the 10-retry cap. The first DUE row of the list is the one
   * the idle-pull-requests worker (every 10 minutes) retries next and is
   * marked as such.
   */
  #idleStatusBadge(status, isNext = false) {
    const cls = { DUE: "bg-warning text-dark", WAITING: "bg-info text-dark", GAVE_UP: "bg-danger" }[status] ?? "bg-secondary";
    const next = isNext
      ? ' <span class="badge bg-primary" title="Next Idle Retry: every 10 minutes, the idle-pull-requests worker takes the first DUE row">next</span>'
      : "";
    return `<span class="badge ${cls}">${this.#escHtml(status)}</span>${next}`;
  }

  /**
   * The pull request's position among its repository's idle ones: 1 is the
   * repository's least retried DUE pull request (oldest among equals), then
   * its other DUE ones, then WAITING, then GAVE_UP. An ordering key after
   * the owner's and repository's last Idle Retry and the retry count.
   */
  #idleRankCell(item) {
    const rank = Number(item.repositoryIdleRank ?? 0);
    if (!Number.isInteger(rank) || rank < 1) return "—";
    return `<span title="Position among the repository's idle pull requests (DUE by retries and age, then WAITING, then GAVE_UP)">${rank}</span>`;
  }

  /**
   * A last Idle Retry timestamp (the owner's, the repository's or the pull
   * request's own), "never" when the worker has not retried it yet: never
   * retried owners and repositories go first in the round-robin.
   */
  #idleLastRetryCell(value, title) {
    if (!value)
      return `<span class="text-muted" title="${this.#escHtml(title)}">never</span>`;
    return `<span title="${this.#escHtml(title)}">${this.#escHtml(value)}</span>`;
  }

  /**
   * When anything last happened to any of the repository's pull requests,
   * idle or not: an ordering key after the rank, so among otherwise equal
   * rows the repository that has been quiet the longest comes first.
   */
  #idleRepositoryActivityCell(item) {
    const value = item.repositoryLastPullRequestUpdate;
    if (!value) return "—";
    return `<span title="Most recent update to any of the repository's pull requests">${this.#escHtml(value)}</span>`;
  }

  /**
   * True for the webhooks API's repositoryPrivate flag in any of the
   * spellings a database-backed JSON payload can carry (true, 1, "1", "true").
   */
  #isPrivateRepository(item) {
    const flag = item.repositoryPrivate;
    return flag === true || ["1", "true"].includes(String(flag ?? "").toLowerCase());
  }

  /**
   * Repository link for an Idle Pull Request, with a lock marker when the
   * repository is private (this page is authenticated, so nothing is
   * redacted here; the public login page is where private rows are hidden).
   */
  #idleRepositoryCell(item) {
    const lock = this.#isPrivateRepository(item)
      ? ' <i class="bi bi-lock-fill text-warning" title="Private repository"></i>'
      : "";
    return `${this.#repoLink(item.repositoryOwner, item.repositoryName)}${lock}`;
  }

  /**
   * The Idle Retry worker's last and next run, above the table: the API
   * projects them from the worker's HealthChecks.io check (its last ping is
   * the end of its last run; it sleeps 10 minutes between runs). A daemon
   * restart or an API-triggered run adds a run, which shifts everything.
   * The table shows the dashboard's own accounts only; the worker still
   * serves every repository, so the hidden rows are counted here.
   */
  #renderIdleWorker(worker, hidden) {
    const el = document.getElementById("pr_idle_worker");
    if (!el) return;

    const icon = document.createElement("i");
    icon.className = "bi bi-hourglass-split me-1";
    const parts = [icon];

    if (!worker?.lastRunAt) {
      const why = worker?.check
        ? "its check has not pinged yet"
        : "no HealthChecks.io check matched";
      parts.push(
        `Idle Retry worker: last run unknown (${why}), so no retry is projected.`,
      );
    } else {
      const minutes = Math.round(Number(worker.intervalSeconds ?? 600) / 60);
      parts.push(
        "Idle Retry worker: last run ",
        this.#strong(worker.lastRunAt),
        ", next run ",
        this.#strong(worker.nextRunAt),
        ` — one retry per run, every ${minutes} min, round-robin by owner then repository; a daemon restart or an API-triggered run adds a run and shifts the projection`,
      );
      if (worker.checkStatus && worker.checkStatus !== "up") {
        parts.push(
          " · HealthChecks.io reports it ",
          this.#strong(worker.checkStatus),
        );
      }
      parts.push(".");
    }

    const hiddenCount = Number(hidden ?? 0);
    if (hiddenCount > 0) {
      const others = document.createElement("span");
      others.className = "text-muted";
      others.textContent = `· ${hiddenCount} idle pull request${hiddenCount === 1 ? "" : "s"} of other accounts not shown (the worker still serves them)`;
      parts.push(" ", others);
    }

    el.replaceChildren(...parts);
  }

  /**
   * A <strong> element holding $text as plain text (never parsed as HTML).
   */
  #strong(text) {
    const strong = document.createElement("strong");
    strong.textContent = String(text ?? "");
    return strong;
  }

  /**
   * The listed row the worker retries next: the one projected for the
   * worker's next run. Without a projection, the first DUE row is next only
   * when nothing is hidden (a hidden repository may be ahead of it).
   */
  #nextIdleRetry(items, worker, hidden) {
    if (worker?.nextRunAt) {
      return items.find((i) => i?.expectedRetryAt === worker.nextRunAt);
    }
    if (Number(hidden ?? 0) > 0) return undefined;
    return items.find((i) => i?.idleStatus === "DUE");
  }

  /**
   * Renders Idle Pull Requests from webhooks GET /pull-requests/idle: open,
   * already processed by the bot and untouched for at least a day, in the
   * API's round-robin order (webhooks Sql/0046), which the table keeps: by
   * Status, then the owner's last Idle Retry, the repository's last Idle
   * Retry (never retried first), Retries, Rank, the repository's last pull
   * request update and Updated At; the columns after Status follow that
   * order. The first DUE row is the next one the webhooks idle-pull-requests
   * worker (every 10 minutes) gives an Idle Retry (marks IDLE); a WAITING
   * row's "Waiting Until" is when its backoff window ends, and "Expected
   * Retry" is the run the API projects for each row (see #renderIdleWorker).
   * The sidebar's Idle Pull Requests switch picks only the dashboard's own
   * accounts' repositories (the default) or every repository the bot serves.
   */
  showWebhookPullRequestsIdle(response) {
    const items = Array.isArray(response?.items) ? response.items : [];
    this.#renderIdleWorker(response?.worker, response?.hidden);
    const nextRetry = this.#nextIdleRetry(
      items,
      response?.worker,
      response?.hidden,
    );
    this.#renderList(items, "pr_idle", "No idle pull requests.", [
      { label: "#Seq", render: (i) => i.sequence },
      { label: "Repository", render: (i) => this.#idleRepositoryCell(i) },
      {
        label: "PR",
        render: (i) =>
          `<a href="https://github.com/${this.#escHtml(i.repositoryOwner)}/${this.#escHtml(i.repositoryName)}/pull/${i.number}" target="_blank" rel="noopener noreferrer">#${i.number}</a>`,
      },
      { label: "Title", render: (i) => this.#fmt(i.title) },
      { label: "Sender", render: (i) => this.#fmt(i.senderLogin) },
      {
        label: "Status",
        render: (i) => this.#idleStatusBadge(i.idleStatus, i === nextRetry),
      },
      {
        label: "Owner Last Retry",
        render: (i) =>
          this.#idleLastRetryCell(
            i.ownerLastIdleRetry,
            "When any of the owner's pull requests last got an Idle Retry",
          ),
      },
      {
        label: "Repo Last Retry",
        render: (i) =>
          this.#idleLastRetryCell(
            i.repositoryLastIdleRetry,
            "When any of the repository's pull requests last got an Idle Retry",
          ),
      },
      {
        label: "Retries",
        render: (i) => `${Number(i.idleRetryCount ?? 0)}/10`,
      },
      { label: "Rank", render: (i) => this.#idleRankCell(i) },
      {
        label: "Repo Last PR Update",
        render: (i) => this.#idleRepositoryActivityCell(i),
      },
      { label: "Updated At", render: (i) => this.#fmt(i.updatedAt) },
      {
        label: "Last Retry",
        render: (i) =>
          this.#idleLastRetryCell(
            i.idleRetryDate,
            "When this pull request last got an Idle Retry (real activity does not reset it)",
          ),
      },
      { label: "Processing Date", render: (i) => this.#fmt(i.processingDate) },
      { label: "Waiting Until", render: (i) => this.#fmt(i.waitingUntil) },
      { label: "Expected Retry", render: (i) => this.#fmt(i.expectedRetryAt) },
    ]);
  }

  /**
   * Renders repository events pending processing.
   */
  showRepositoriesProcessing(response) {
    this.#renderProcessingList(response, "repositories_processing", [
      { label: "#Seq", render: (i) => i.sequence },
      { label: "Repository", render: (i) => this.#fmt(i.fullName) },
      { label: "Owner", render: (i) => this.#fmt(i.ownerLogin) },
      { label: "Last Action", render: (i) => this.#fmt(i.lastAction) },
      { label: "Installation Action", render: (i) => this.#fmt(i.installationAction) },
      { label: "Sender", render: (i) => this.#fmt(i.senderLogin) },
      { label: "State", render: (i) => this.#stateBadge(i.processingState) },
      { label: "Processing Date", render: (i) => this.#fmt(i.processingDate) },
      { label: "Receiver", render: (i) => this.#fmt(i.webhooksReceiverVersion) },
      { label: "Handler", render: (i) => this.#fmt(i.webhooksHandlerVersion) },
      { label: "Bot", render: (i) => this.#fmt(i.gstracciniBotVersion) },
    ]);
  }

  /**
   * Renders user records pending processing. Unlike other entities,
   * github_users is a global table with no repository/PR context and no
   * Sender* columns.
   */
  showUsersProcessing(response) {
    this.#renderProcessingList(response, "users_processing", [
      { label: "#Seq", render: (i) => i.sequence },
      { label: "Login", render: (i) => this.#fmt(i.login) },
      { label: "Full Name", render: (i) => this.#fmt(i.fullName) },
      { label: "Email", render: (i) => this.#fmt(i.email) },
      { label: "User ID", render: (i) => this.#fmt(i.userId) },
      { label: "State", render: (i) => this.#stateBadge(i.processingState) },
      { label: "Processing Date", render: (i) => this.#fmt(i.processingDate) },
      { label: "Receiver", render: (i) => this.#fmt(i.webhooksReceiverVersion) },
      { label: "Handler", render: (i) => this.#fmt(i.webhooksHandlerVersion) },
      { label: "Bot", render: (i) => this.#fmt(i.gstracciniBotVersion) },
    ]);
  }

  /**
   * Renders a compact action-panel list (name + optional description +
   * embedded "Run" button per row) into the sidebar, shared by the webhooks
   * workers and GStraccini jobs panels.
   */
  #renderActionList(rows, elementId, descriptionIndex = null) {
    const container = document.getElementById(elementId);
    if (!container) return;

    container.innerHTML = rows
      .map((row) => {
        const name = row[0];
        const runBtn = row[row.length - 1];
        const description = descriptionIndex !== null ? row[descriptionIndex] : "";
        return `<div class="action-item">
          <div class="action-item-info">
            <span class="action-item-name">${name}</span>
            ${description ? `<span class="action-item-desc" title="${description}">${description}</span>` : ""}
          </div>
          ${runBtn}
        </div>`;
      })
      .join("");
  }

  /**
   * Renders the background workers list from the webhooks /workers endpoint
   * as an action panel, each row carrying an embedded "Run" button (rendered
   * server-side, same pattern as the queues purge button).
   */
  showWorkers(response) {
    const counterEl = document.getElementById("counter_webhooks_workers");
    if (counterEl) counterEl.textContent = response.total ?? 0;

    this.#renderActionList(response.workers.slice(1), "webhooks_workers", 1);

    if (this.eventAssignedWorkers === true) return;
    this.eventAssignedWorkers = true;

    document.getElementById("webhooks_workers")?.addEventListener("click", (e) => {
      const runButton = e.target.closest('[data-action="run-worker"]');
      if (!runButton) return;

      const { name } = runButton.dataset;
      window.confirmRunWorker?.(name, () => window.runWorker?.(name));
    });
  }

  /**
   * Renders the GStraccini bot background jobs list as an action panel, each
   * row carrying an embedded "Run" button (same pattern as the webhooks
   * workers panel).
   */
  showGStracciniJobs(response) {
    const counterEl = document.getElementById("counter_gstraccini_jobs");
    if (counterEl) counterEl.textContent = response.total ?? 0;

    this.#renderActionList(response.jobs.slice(1), "gstraccini_jobs");

    if (this.eventAssignedGStracciniJobs === true) return;
    this.eventAssignedGStracciniJobs = true;

    document.getElementById("gstraccini_jobs")?.addEventListener("click", (e) => {
      const runButton = e.target.closest('[data-action="run-job"]');
      if (!runButton) return;

      const { name } = runButton.dataset;
      window.confirmRunJob?.(name, () => window.runJob?.(name));
    });
  }

  /**
   * Renders the workflow runs *management* table (latest status of every
   * tracked workflow run, from the webhooks /workflow-runs endpoint) with
   * per-row Retry and Delete buttons rendered server-side, same pattern as
   * the workers/GStraccini jobs action panels. Retry is only enabled when
   * the row's conclusion is failure/timed_out/cancelled/action_required.
   * Distinct from the read-only "Workflow Runs" table drawn in showWebhook,
   * which shows the dashboard's own pre-rendered badge view.
   */
  showWorkflowRunsManagement(response) {
    const counterEl = document.getElementById("counter_workflow_runs_management");
    if (counterEl) counterEl.textContent = response.total ?? 0;

    this.chartManager.drawDataTable(response.workflow_runs, "workflow_runs_management", CHART_OPTIONS.table);

    if (this.eventAssignedWorkflowRunsManagement === true) return;
    this.eventAssignedWorkflowRunsManagement = true;

    document.getElementById("workflow_runs_management")?.addEventListener("click", (e) => {
      const retryButton = e.target.closest('[data-action="retry-workflow-run"]');
      if (retryButton && !retryButton.disabled) {
        const { workflowRunId } = retryButton.dataset;
        window.confirmRetryWorkflowRun?.(workflowRunId, () => window.retryWorkflowRun?.(workflowRunId));
        return;
      }

      const deleteButton = e.target.closest('[data-action="delete-workflow-run"]');
      if (deleteButton) {
        const { workflowRunId } = deleteButton.dataset;
        window.confirmDeleteWorkflowRun?.(workflowRunId, () => window.deleteWorkflowRun?.(workflowRunId));
      }
    });
  }

  /**
   * Draws the 5 most recent releases (from the webhooks project's releases
   * table, already sorted newest-first) on the main dashboard. The counter
   * shows the true total release count, not just the 5 rows shown here —
   * "View All" links to the dedicated releases page for the rest.
   */
  showReleases(response) {
    const rows = Array.isArray(response.releases) ? response.releases : [];
    const recent = rows.length > 1 ? [rows[0], ...rows.slice(1, 6)] : rows;
    this.chartManager.drawDataTable(recent, "releases_recent", CHART_OPTIONS.table);

    const counterEl = document.getElementById("counter_releases_recent");
    if (counterEl) counterEl.textContent = response.total ?? Math.max(0, rows.length - 1);
  }

  /**
   * Draws a wire guard data table using the chart manager.
   */
  showWireGuard(response) {
    this.chartManager.drawDataTable(response.wireguard, "wireguard", CHART_OPTIONS.table);
  }

  /**
   * Renders per-host server health for every configured OCI host
   * (Vinhedo1-4): a CPU/Memory/Disk gauge row plus the detailed metrics
   * table (load, memory, disk, services), one card per host. Osasco's
   * gauges live in a separate static card populated by showCPanel().
   */
  showSystemReport(response) {
    const container = document.getElementById("server_health_ssh_hosts");
    const counterEl = document.getElementById("counter_server_health");
    if (!container) return;

    const reports = Array.isArray(response.system_reports) ? response.system_reports : [];
    if (counterEl) counterEl.textContent = 1 + reports.length;

    if (reports.length === 0) {
      container.innerHTML = '<p class="text-muted text-center py-3 mb-0">No additional servers configured</p>';
      return;
    }

    container.innerHTML = reports
      .map((report, i) => `
        <div class="server-health-card">
          <div class="server-health-name">${this.#escHtml(report.name)}</div>
          <div class="server-health-gauges">
            <div id="gauge_chart_ssh_${i}_cpu" class="kpi-tile"></div>
            <div id="gauge_chart_ssh_${i}_memory" class="kpi-tile"></div>
            <div id="gauge_chart_ssh_${i}_disk" class="kpi-tile"></div>
          </div>
          <div id="system_report_${i}" class="section-content"></div>
        </div>`)
      .join('');

    const gaugeOptions = {
      width: "100%",
      height: "100%",
      min: 0,
      max: 100,
      greenFrom: 0,
      greenTo: 75,
      yellowFrom: 75,
      yellowTo: 90,
      redFrom: 90,
      redTo: 100,
    };

    reports.forEach((report, i) => {
      const metrics = report.metrics ?? {};
      this.chartManager.drawGaugeChart("CPU", metrics.cpu?.percent ?? 0, `gauge_chart_ssh_${i}_cpu`, gaugeOptions);
      this.chartManager.drawGaugeChart("Memory", metrics.memory?.percent ?? 0, `gauge_chart_ssh_${i}_memory`, gaugeOptions);
      this.chartManager.drawGaugeChart("Disk", metrics.disk?.percent ?? 0, `gauge_chart_ssh_${i}_disk`, gaugeOptions);

      const tableEl = document.getElementById(`system_report_${i}`);
      if (report.rows && report.rows.length > 0) {
        this.chartManager.drawDataTable(report.rows, `system_report_${i}`, CHART_OPTIONS.table);
      } else if (tableEl) {
        tableEl.innerHTML = '<p class="text-muted text-center py-2 mb-0 small">Unable to reach this host</p>';
      }
    });
  }

  /**
   * Renders processing state counts from the webhooks /statistics endpoint as a table.
   * Rows = database tables, columns = processing states (NEW, RE_REQUESTED, UPDATED, PROCESSING, PROCESSED).
   */
  showWebhookProcessingStats(response) {
    const states = ["NEW", "RE_REQUESTED", "UPDATED", "PROCESSING", "IDLE", "PROCESSED"];
    const pendingStates = ["NEW", "RE_REQUESTED", "UPDATED", "PROCESSING", "IDLE"];
    const tables = [
      "github_branches",
      "github_comments",
      "github_installations",
      "github_issues",
      "github_pull_requests",
      "github_pushes",
      "github_repositories",
      "github_users",
      "github_workflow_runs",
    ];

    const header = ["Table", ...states, "Total"];
    const counts = tables.map((table) => states.map((state) => Number(response[state]?.[table] ?? 0)));
    const rows = tables.map((table, t) => {
      const displayName = table.replace(/_/g, " ").replace(/\b\w/g, (c) => c.toUpperCase());
      const rowTotal = counts[t].reduce((s, n) => s + n, 0);
      return [
        displayName,
        ...counts[t].map((n, i) =>
          states[i] === "PROCESSED" ? this.#countBadge(n, "badge-count-neutral") : this.#countBadge(n)
        ),
        this.#countBadge(rowTotal, "badge-count-total"),
      ];
    });

    const data = [header, ...rows];

    const counterEl = document.getElementById("counter_webhook_processing_stats");
    if (counterEl) {
      const total = counts.reduce((sum, row) => sum + row.reduce((s, n) => s + n, 0), 0);
      counterEl.innerHTML = total;
    }

    const botQueueTotal = pendingStates.reduce(
      (sum, state) => sum + tables.reduce((s, table) => s + (response[state]?.[table] ?? 0), 0),
      0
    );

    this.chartManager.drawGaugeChart("Bot Queue", botQueueTotal, "gauge_chart_bot_queue", {
      width: "100%",
      height: "100%",
      min: 0,
      max: 1000,
      greenFrom: 0,
      greenTo: 50,
      yellowFrom: 50,
      yellowTo: 200,
      redFrom: 200,
      redTo: 1000,
    });

    this.chartManager.drawChartByType(data, "table", "webhook_processing_stats", CHART_OPTIONS.table);
  }
}
