@section("scripts")
<script type="text/javascript">
    $('.select2').select2();

    // The department tab the board is currently showing. The search box has to
    // reuse it: it used to force 'all', which silently swapped the lane view for
    // the department-grouped one - and the Pre-Inspection (ghost) lane only
    // exists in the lane view, so searching for a project sitting in it found
    // nothing. Calling projectList() with no argument keeps the current tab.
    // Declared before the first call below: projectList() writes to it.
    let currentDepartment = "{{ $selectedDepartment }}";

    // "Hide New Construction": remembered per board in this browser. Read before
    // the first load so the board opens the way it was left. Hidden projects
    // stay hidden from the search too (client decision).
    const HIDE_NC_KEYS = { board: "crm.board.hideNewConstruction", zones: "crm.zones.hideNewConstruction" };

    function readHideNc(board) {
        try {
            return window.localStorage.getItem(HIDE_NC_KEYS[board]) === "1";
        } catch (e) {
            return false;
        }
    }

    function saveHideNc(board, value) {
        try {
            window.localStorage.setItem(HIDE_NC_KEYS[board], value ? "1" : "0");
        } catch (e) {}
    }

    function showHiddenNcCount(target, count, hiding) {
        $(target).text(hiding && count > 0 ? "(" + count + " hidden)" : "");
    }

    $("#hideNewConstruction").prop("checked", readHideNc("board"));

    $("#hideNewConstruction").on("change", function() {
        saveHideNc("board", this.checked);
        projectList();
    });

    // A Funding-Manager-only user has no Operational tab, so nothing to load.
    @unless (auth()->user()->isZoneOnlyUser())
    projectList("{{$selectedDepartment}}");
    @endunless

    function projectList(value) {
        if (typeof value !== "undefined" && value !== null) {
            currentDepartment = value;
        }
        let search = $("#search").val();
        $.ajax({
            method: "POST",
            url: "{{ route('projects.list') }}",
            data : {"_token": "{{ csrf_token() }}",id:currentDepartment,search:search,hide_nc:$("#hideNewConstruction").is(":checked") ? 1 : 0},
            success: function(response) {
                $('#projectlist').empty();
                $('#projectlist').append(response);
                showHiddenNcCount("#hideNewConstructionCount", parseInt($("#projectListHiddenNc").data("count"), 10) || 0, $("#hideNewConstruction").is(":checked"));
            },
            error: function(error) {
                console.log(error.responseJSON.message);
            }
        })
    }

    // $("#btnSearch").click(function(){
    //     projectList('all');
    // })
    
    let projectSearchTimer;
    $("#search").on("input", function() {
        clearTimeout(projectSearchTimer);
        projectSearchTimer = setTimeout(function() {
            projectList();
        }, 250);
    });



    $("#openproject").click(function() {
        $("#createproject").modal("show");
        $.ajax({
            method: "GET",
            url: "{{ route('projects.create') }}",
            success: function(response) {
                $('#empform').empty();
                $('#empform').append(response);
            },
            error: function(error) {
                console.log(error.responseJSON.message);
            }
        })
    });

    function edit(id) {
        $("#createproject").modal("show");
        $.ajax({
            method: "GET",
            url: "{{ url('projects') }}" + "/" + id + "/edit",
            success: function(response) {
                $('#empform').empty();
                $('#empform').append(response);
            },
            error: function(error) {
                console.log(error.responseJSON.message);
            }
        })
    }

    function SubmitForm() {
        $("#btnFormSubmit").click();
    }

    $(document).on('submit', '#form', function(e) {
        e.preventDefault();

        let assignRoute = $("#route").val();
        let userId = $("#user_id").val();
        let method = (userId == "" ? "POST" : "PUT");

        // Empty all messages before sending requests again
        $("div.message").html('');

        $.ajax({
            url: assignRoute,
            headers: {
                'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
            },
            method: "POST",
            data: new FormData(this),
            processData: false,
            contentType: false,
            cache: false,
            dataType: 'json',
            success: function(response) {
                if (response.status == 200) {
                    $("#form")[0].reset();
                    $("#createproject").modal("hide");
                    projectList();
                }
            },
            error: function(error) {
                if (error) {
                    $.each(error.responseJSON.errors, function(index, value) {
                        $("#" + index + "_message").html(value[0])
                    });
                }
            }
        });
    });

    @can('View Zones')
    /* ------------------------------------------------------------ Zones tab
       The board is a fragment of its own: it is fetched the first time the tab
       is opened, and re-fetched whenever a filter changes or a project moves.
       Its search box, finance and department filters and the Pre NTP /
       Archived box buttons are inside the fragment, so every handler here is delegated. */
    let zoneBoardLoaded = false;
    let zoneBoardSearchTimer;
    // The fragment is replaced on every fetch, so the filters live out here
    // rather than being read back off the markup.
    // `box` is the slug of the open box (Pre NTP, Archived), "" for the columns.
    const zoneBoard = { search: "", department: "all", finance: "all", box: "", hideNc: readHideNc("zones") };

    function loadZoneBoard(keepSearchFocus) {
        const container = $("#zoneBoardContainer");

        if (!container.length) {
            return;
        }

        zoneBoardLoaded = true;

        $.ajax({
            method: "GET",
            url: "{{ route('zones.board') }}",
            data: {
                search: zoneBoard.search,
                department: zoneBoard.department,
                finance: zoneBoard.finance,
                box: zoneBoard.box,
                hide_nc: zoneBoard.hideNc ? 1 : 0,
            },
            success: function(response) {
                container.html(response);
                initZoneBoardFinance();

                // Typing re-renders the board, which would otherwise steal the
                // caret out of the search box mid-word.
                if (keepSearchFocus) {
                    const input = document.getElementById("zoneBoardSearch");

                    if (input) {
                        input.focus();
                        input.setSelectionRange(input.value.length, input.value.length);
                    }
                }
            },
            error: function(error) {
                container.html('<div class="alert alert-danger">The zones board could not be loaded.</div>');
                console.log(error);
            }
        });
    }

    // The finance filter is searchable. The board's markup is replaced on every
    // fetch, so Select2 is started again each time; it fires "change" on the
    // select itself, which the handler below listens for.
    function initZoneBoardFinance() {
        const select = $("#zoneBoardFinance");

        if (!select.length || !$.fn.select2) {
            return;
        }

        select.select2({
            width: "100%",
            dropdownAutoWidth: true,
        });
    }

    $(document).on("shown.bs.tab", "#workspace-tab-zones", function() {
        if (!zoneBoardLoaded) {
            loadZoneBoard();
        }
    });

    $(document).on("input", "#zoneBoardSearch", function() {
        zoneBoard.search = $(this).val();
        clearTimeout(zoneBoardSearchTimer);
        zoneBoardSearchTimer = setTimeout(function() {
            loadZoneBoard(true);
        }, 300);
    });

    $(document).on("change", "#zoneBoardHideNc", function() {
        zoneBoard.hideNc = this.checked;
        saveHideNc("zones", this.checked);
        loadZoneBoard();
    });

    $(document).on("change", "#zoneBoardFinance", function() {
        zoneBoard.finance = String($(this).val());
        loadZoneBoard();
    });

    $(document).on("click", "[data-zone-department]", function() {
        zoneBoard.department = String($(this).data("zone-department"));
        loadZoneBoard();
    });

    $(document).on("click", "[data-zone-board-box]", function() {
        zoneBoard.box = String($(this).data("zone-board-box") || "");
        loadZoneBoard();
    });

    // Fired by the zone move modal once a move has been written.
    document.addEventListener("zone:moved", function() {
        loadZoneBoard();
    });

    // A page opened straight on the Zones tab loads it immediately.
    $(function() {
        if ($("#workspace-tab-zones").hasClass("active")) {
            loadZoneBoard();
        }
    });
    @endcan
</script>
@endsection
